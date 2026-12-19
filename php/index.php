<?php
/**
 * Tiny HTTP front for dhscanner's PHP pipeline.
 *
 * Replaces the previous Laravel-based front: that one shipped the entire
 * `laravel/laravel` skeleton (HTTP kernel, session middleware, CSRF
 * verifier, routing layer, view layer, ...) just to expose a couple of
 * URLs. CSRF middleware in particular silently 419'd every POST the
 * workers sent, which was a recurring foot-gun.
 *
 * This file IS the entire HTTP surface, served by `php -S` (PHP's
 * built-in dev / single-tenant server -- fine for the in-cluster usage
 * pattern we have here):
 *
 *   GET  /healthcheck    -> 200 {"healthy": true}
 *   POST /to/php/ast     -> NodeDumper output of nikic/PhpParser ; a
 *                           `*.blade.php` upload is compiled to plain PHP
 *                           first ( Laravel's BladeCompiler ) ; a foreach
 *                           over a short constant list is unrolled
 *                           ( ConstantLoopUnroller )
 *
 * `php -S` invokes this script for every incoming request. We dispatch
 * on (REQUEST_METHOD, URI path) and emit the body directly via `echo`.
 * Returning `true` (or simply not returning) tells the built-in server
 * that the request was handled; returning `false` would tell it to fall
 * back to static-file serving from the document root, which we never want.
 *
 * Blade : a `*.blade.php` file ( the upload's name ) is compiled by
 * Laravel's own BladeCompiler, and the whole compiled PHP is parsed like
 * any php file : `@php .. @endphp` and `{{ $x }}` become `<?php .. ?>`, the
 * markup stays inline html ( nulled as usual ), so the lines stay where
 * they were. `@include( 'a.b' )` stays a call, `$__env->make( 'a.b', .. )`.
 * The previous front kept only the `<?php ?>` chunks, joined, and dropped
 * the includes.
 */

require __DIR__ . '/vendor/autoload.php';

use PhpParser\Error;
use PhpParser\NodeDumper;
use PhpParser\ParserFactory;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;

/**
 * Same string / inline-HTML normalization the previous Laravel front
 * applied. The downstream Haskell parser (dhscanner.1.parsers/PhpParser.y)
 * expects this exact shape, so the body is byte-equivalent to the
 * previous implementation; only the HTTP layer around it changed.
 */
final class StringNormalizer extends NodeVisitorAbstract
{
    public function enterNode(Node $node)
    {
        if (
            ($node instanceof Node\Scalar\String_) ||
            ($node instanceof Node\Scalar\EncapsedStringPart)
        ) {
            $raw = str_replace('"', '', $node->value);
            $one_liner = preg_replace('/\s+/', ' ', $raw);
            $node->value = '"' . $one_liner . '"';
        }
        if ($node instanceof Node\Stmt\InlineHTML) {
            $node->value = 'null';
        }
        return null;
    }
}

/**
 * A variable a blade template reads but never binds : Laravel injects it
 * ( the data array of `view( 'a.b', [ 'k' => .. ] )`, or every variable of
 * the parent template for `@include` ). Dumped as
 *
 *     BladePhp_UnboundVar[l:c - l:c]( name: Scalar_String[..]( value: "k" ) )
 *
 * and lowered by the parsers to `<dhscanner-instrumentation>[unbound-var-blade-php-file]( 'k' )`.
 */
final class BladePhpUnboundVar extends Node\Expr
{
    public Node\Scalar\String_ $name;

    public function __construct(Node\Scalar\String_ $name, array $attributes = [])
    {
        $this->attributes = $attributes;
        $this->name = $name;
    }

    public function getSubNodeNames(): array
    {
        return ['name'];
    }

    public function getType(): string
    {
        return 'BladePhp_UnboundVar';
    }
}

/**
 * The unbound variables of a compiled blade file : every top level read of
 * a `$name` no earlier statement bound, in order of execution ( the right
 * side of an assignment before its left side ). Functions, methods,
 * closures and classes have scopes of their own, so they are not entered
 * ( closure `use ( $x )` is a read ). A binding in a branch counts as a
 * binding after it. Superglobals, `$this` and Blade's own internals
 * ( `$__env`, `$__data`, .. ) are not reported.
 *
 * Returns name => the first unbound read ( its node, for the location ).
 */
final class UnboundVars
{
    private const IGNORED = [
        'this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE',
        '_SESSION', '_REQUEST', '_ENV', 'argv', 'argc',
    ];

    /** @var array<string, true> */
    private array $bound = [];

    /** @var array<string, Node\Expr\Variable> */
    private array $unbound = [];

    /** @param Node[] $stmts */
    public static function of(array $stmts): array
    {
        $walker = new self();
        $walker->walk($stmts);
        return $walker->unbound;
    }

    private function walk($node): void
    {
        if (is_array($node)) {
            foreach ($node as $n) {
                $this->walk($n);
            }
            return;
        }
        if (!($node instanceof Node)) {
            return;
        }
        if (
            $node instanceof Node\Stmt\Function_ ||
            $node instanceof Node\Stmt\ClassLike ||
            $node instanceof Node\Expr\ArrowFunction
        ) {
            return;
        }
        if ($node instanceof Node\Expr\Closure) {
            foreach ($node->uses as $use) {
                $this->read($use->var);
            }
            return;
        }
        if ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignRef) {
            $this->walk($node->expr);
            $this->bind($node->var);
            return;
        }
        if ($node instanceof Node\Stmt\Foreach_) {
            $this->walk($node->expr);
            $this->bind($node->keyVar);
            $this->bind($node->valueVar);
            $this->walk($node->stmts);
            return;
        }
        if ($node instanceof Node\Stmt\Catch_) {
            $this->bind($node->var);
            $this->walk($node->stmts);
            return;
        }
        if ($node instanceof Node\Stmt\Global_ || $node instanceof Node\Stmt\Static_) {
            foreach ($node->vars as $v) {
                $this->bind($v instanceof Node\Stmt\StaticVar ? $v->var : $v);
            }
            return;
        }
        if ($node instanceof Node\Expr\Variable) {
            $this->read($node);
            return;
        }
        foreach ($node->getSubNodeNames() as $sub) {
            $this->walk($node->$sub);
        }
    }

    /** an assignment target : `$x`, `$x[ .. ]`, `[ $a, $b ]` / `list( .. )` ; anything else is read */
    private function bind($target): void
    {
        if ($target instanceof Node\Expr\Variable && is_string($target->name)) {
            $this->bound[$target->name] = true;
            return;
        }
        if ($target instanceof Node\Expr\ArrayDimFetch) {
            $this->walk($target->dim);
            $this->bind($target->var);
            return;
        }
        if ($target instanceof Node\Expr\Array_ || $target instanceof Node\Expr\List_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    $this->walk($item->key);
                    $this->bind($item->value);
                }
            }
            return;
        }
        $this->walk($target);
    }

    private function read($var): void
    {
        if (!($var instanceof Node\Expr\Variable)) {
            $this->walk($var);
            return;
        }
        $name = $var->name;
        if (!is_string($name)) {
            $this->walk($name);
            return;
        }
        if (
            isset($this->bound[$name]) ||
            isset($this->unbound[$name]) ||
            in_array($name, self::IGNORED, true) ||
            str_starts_with($name, '__')
        ) {
            return;
        }
        $this->unbound[$name] = $var;
    }
}

/**
 * Prepend `$k = BladePhp_UnboundVar( 'k' );` for every unbound variable,
 * located at its first unbound read, so the dataflow from the injected
 * value starts there.
 *
 * @param Node[] $stmts
 * @return Node[]
 */
function bind_unbound_vars(array $stmts): array
{
    $prologue = [];
    foreach (UnboundVars::of($stmts) as $name => $read) {
        $attrs = $read->getAttributes();
        $value = new BladePhpUnboundVar(new Node\Scalar\String_($name, $attrs), $attrs);
        $assign = new Node\Expr\Assign(new Node\Expr\Variable($name, $attrs), $value, $attrs);
        $prologue[] = new Node\Stmt\Expression($assign, $attrs);
    }
    return array_merge($prologue, $stmts);
}

/**
 * A php superglobal entry with a constant key ( `$GLOBALS['k']` ; `$_GET` /
 * `$_POST` later ). Dumped as
 *
 *     NativePhp_Globals[l:c - l:c]( name: Scalar_String( "GLOBALS" ) key: Scalar_String( "k" ) )            read
 *     NativePhp_Globals[l:c - l:c]( name: .. key: .. value: <exp> )                                          write
 *
 * and lowered by the parsers to `<dhscanner-instrumentation>[native-php-globals-read]( 'GLOBALS', 'k' )` /
 * `<dhscanner-instrumentation>[native-php-globals-write]( 'GLOBALS', 'k', v )`.
 */
final class NativePhpGlobals extends Node\Expr
{
    public Node\Scalar\String_ $name;
    public Node\Scalar\String_ $key;
    public ?Node\Expr $value;

    public function __construct(Node\Scalar\String_ $name, Node\Scalar\String_ $key, ?Node\Expr $value, array $attributes = [])
    {
        $this->attributes = $attributes;
        $this->name = $name;
        $this->key = $key;
        $this->value = $value;
    }

    public function getSubNodeNames(): array
    {
        return $this->value === null ? ['name', 'key'] : ['name', 'key', 'value'];
    }

    public function getType(): string
    {
        return 'NativePhp_Globals';
    }
}

/**
 * `$GLOBALS['k']` -> NativePhp_Globals( 'GLOBALS', 'k' ) ; `$GLOBALS['k'] = v`
 * -> NativePhp_Globals( 'GLOBALS', 'k', v ). Any php file. A dynamic key
 * ( `$GLOBALS[ $k ]` ) stays as is. Bottom up : the read is replaced first,
 * then the assignment around it becomes the write.
 */
final class NativeGlobalsNormalizer extends NodeVisitorAbstract
{
    private const SUPERGLOBALS = ['GLOBALS'];

    public function leaveNode(Node $node)
    {
        if (
            $node instanceof Node\Expr\ArrayDimFetch &&
            $node->var instanceof Node\Expr\Variable &&
            is_string($node->var->name) &&
            in_array($node->var->name, self::SUPERGLOBALS, true) &&
            $node->dim instanceof Node\Scalar\String_
        ) {
            $name = new Node\Scalar\String_($node->var->name, $node->var->getAttributes());
            return new NativePhpGlobals($name, $node->dim, null, $node->getAttributes());
        }
        if (
            $node instanceof Node\Expr\Assign &&
            $node->var instanceof NativePhpGlobals &&
            $node->var->value === null
        ) {
            return new NativePhpGlobals($node->var->name, $node->var->key, $node->expr, $node->getAttributes());
        }
        return null;
    }
}

/**
 * Laravel view names -> the template file they render, by Laravel's default
 * convention ( dots, or slashes, are directories under `resources/views`,
 * a leading slash dropped, `.blade.php` appended ) :
 *
 *     view( 'a.b', [ .. ] )                ->  view( 'resources/views/a/b.blade.php', [ .. ] )
 *     @include( 'a.b' )  ( compiled )      ->  $__env->make( 'resources/views/a/b.blade.php', .. )
 *
 * `view` is the global helper ( any php file, blade or not ), `$__env->make`
 * is what Blade compiles `@include` ( and `@extends` ) to. Only a constant
 * name is rewritten ; a namespaced `pkg::a.b` or a dynamic name stays as is.
 */
final class ViewNameNormalizer extends NodeVisitorAbstract
{
    public function enterNode(Node $node)
    {
        $isView =
            $node instanceof Node\Expr\FuncCall &&
            $node->name instanceof Node\Name &&
            strtolower($node->name->getLast()) === 'view' &&
            count($node->name->getParts()) === 1;
        $isMake =
            $node instanceof Node\Expr\MethodCall &&
            $node->var instanceof Node\Expr\Variable &&
            $node->var->name === '__env' &&
            $node->name instanceof Node\Identifier &&
            $node->name->toString() === 'make';
        if (!$isView && !$isMake) {
            return null;
        }
        $first = $node->args[0] ?? null;
        if (!($first instanceof Node\Arg) || !($first->value instanceof Node\Scalar\String_)) {
            return null;
        }
        $name = $first->value->value;
        if (preg_match('#^/?[A-Za-z0-9_\-]+([./][A-Za-z0-9_\-]+)*$#', $name) !== 1) {
            return null;
        }
        $path = str_replace('.', '/', ltrim($name, '/'));
        $first->value->value = 'resources/views/' . $path . '.blade.php';
        return null;
    }
}

/**
 * A `foreach` over a short list of constants is unrolled, one copy of the
 * body per item, and the item's constant is propagated into that copy :
 *
 *     private $parts = [ 'users', 'posts' ];          // a private property no method assigns
 *     foreach ( $this->parts as $part ) {             // ( or a constant array literal )
 *         $method = "import_{$part}";
 *         $this->{$method}();
 *     }
 *
 * becomes
 *
 *     $part = 'users';  $method = "import_users";  $this->import_users();
 *     $part = 'posts';  $method = "import_posts";  $this->import_posts();
 *
 * so a method name built from the item is a constant name again. The
 * copies keep the body's locations ( the item's assignment is located at
 * the loop variable, its value at the item ). Unrolled only : at most
 * UNROLL_MAX items, each a string or an integer ( a constant key too
 * when the loop binds a key ), a plain loop variable, by value, and no
 * `break` / `continue` in the body. A loop variable the body assigns
 * stops being a constant from there on ; so does any variable assigned
 * inside a nested statement, after it.
 */
final class ConstantLoopUnroller extends NodeVisitorAbstract
{
    private const UNROLL_MAX = 64;

    /** @var array<int, array<string, Node\Expr\Array_>> constant private properties, per enclosing class */
    private array $classes = [];

    public function enterNode(Node $node)
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classes[] = self::constantProperties($node);
        }
        return null;
    }

    public function leaveNode(Node $node)
    {
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classes);
            return null;
        }
        if (!($node instanceof Node\Stmt\Foreach_)) {
            return null;
        }
        $items = $this->constantItems($node->expr);
        if (
            $items === null ||
            count($items) === 0 ||
            count($items) > self::UNROLL_MAX ||
            $node->byRef ||
            !self::plainVariable($node->valueVar) ||
            ($node->keyVar !== null && !self::plainVariable($node->keyVar)) ||
            self::breaks($node->stmts)
        ) {
            return null;
        }
        $unrolled = [];
        foreach ($items as $index => $item) {
            $known = [];
            if ($node->keyVar !== null) {
                $key = $item->key ?? new Node\Scalar\Int_($index, $item->getAttributes());
                $unrolled[] = self::assign($node->keyVar, $key);
                $known[$node->keyVar->name] = $key;
            }
            $unrolled[] = self::assign($node->valueVar, $item->value);
            $known[$node->valueVar->name] = $item->value;
            $body = self::copy($node->stmts);
            Propagation::stmts($body, $known);
            array_push($unrolled, ...$body);
        }
        return $unrolled;
    }

    /** @return Node\ArrayItem[]|null the items of a constant array the loop iterates */
    private function constantItems(Node\Expr $iterated): ?array
    {
        $array = $iterated;
        if (
            $iterated instanceof Node\Expr\PropertyFetch &&
            $iterated->var instanceof Node\Expr\Variable &&
            $iterated->var->name === 'this' &&
            $iterated->name instanceof Node\Identifier
        ) {
            $properties = end($this->classes);
            $array = $properties === false ? null : ($properties[$iterated->name->toString()] ?? null);
        }
        if (!($array instanceof Node\Expr\Array_) || !self::constantArray($array)) {
            return null;
        }
        return $array->items;
    }

    /** @return array<string, Node\Expr\Array_> */
    private static function constantProperties(Node\Stmt\ClassLike $class): array
    {
        $properties = [];
        foreach ($class->getProperties() as $property) {
            if (!$property->isPrivate() || $property->isStatic()) {
                continue;
            }
            foreach ($property->props as $prop) {
                if ($prop->default instanceof Node\Expr\Array_ && self::constantArray($prop->default)) {
                    $properties[$prop->name->toString()] = $prop->default;
                }
            }
        }
        foreach (self::assignedProperties($class) as $name) {
            unset($properties[$name]);
        }
        return $properties;
    }

    /** the names of the `$this->p` a method of the class assigns ( any target position ) */
    private static function assignedProperties(Node\Stmt\ClassLike $class): array
    {
        $finder = new NodeFinder();
        $assigned = [];
        $targets = [];
        foreach ($finder->find($class->stmts, fn (Node $n) => true) as $n) {
            if ($n instanceof Node\Expr\Assign || $n instanceof Node\Expr\AssignRef || $n instanceof Node\Expr\AssignOp) {
                $targets[] = $n->var;
            } elseif ($n instanceof Node\Expr\PreInc || $n instanceof Node\Expr\PreDec || $n instanceof Node\Expr\PostInc || $n instanceof Node\Expr\PostDec) {
                $targets[] = $n->var;
            } elseif ($n instanceof Node\Stmt\Unset_) {
                array_push($targets, ...$n->vars);
            } elseif ($n instanceof Node\Stmt\Foreach_) {
                $targets[] = $n->valueVar;
                if ($n->keyVar !== null) {
                    $targets[] = $n->keyVar;
                }
            }
        }
        foreach ($targets as $target) {
            foreach ($finder->findInstanceOf([$target], Node\Expr\PropertyFetch::class) as $fetch) {
                if ($fetch->var instanceof Node\Expr\Variable && $fetch->var->name === 'this' && $fetch->name instanceof Node\Identifier) {
                    $assigned[] = $fetch->name->toString();
                }
            }
        }
        return $assigned;
    }

    private static function constantArray(Node\Expr\Array_ $array): bool
    {
        foreach ($array->items as $item) {
            if (
                $item === null ||
                $item->byRef ||
                $item->unpack ||
                !self::constant($item->value) ||
                ($item->key !== null && !self::constant($item->key))
            ) {
                return false;
            }
        }
        return true;
    }

    private static function constant(Node $value): bool
    {
        return $value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_;
    }

    private static function plainVariable(?Node $var): bool
    {
        return $var instanceof Node\Expr\Variable && is_string($var->name);
    }

    /** a `break` / `continue` anywhere in the body ( nested loops included : kept simple ) */
    private static function breaks(array $stmts): bool
    {
        return (new NodeFinder())->findFirst($stmts, fn (Node $n) => $n instanceof Node\Stmt\Break_ || $n instanceof Node\Stmt\Continue_) !== null;
    }

    private static function assign(Node\Expr\Variable $var, Node\Expr $value): Node\Stmt\Expression
    {
        $attributes = $var->getAttributes();
        $assign = new Node\Expr\Assign(clone $var, self::copy([$value])[0], $attributes);
        return new Node\Stmt\Expression($assign, $attributes);
    }

    /** a deep copy, locations kept */
    private static function copy(array $nodes): array
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class extends NodeVisitorAbstract {
            public function enterNode(Node $node)
            {
                return clone $node;
            }
        });
        return $traverser->traverse($nodes);
    }
}

/**
 * Constant propagation over the statements of one unrolled copy : a
 * variable known to hold a constant string or integer is folded into a
 * string interpolation ( `"import_{$part}"` ), a concatenation, and a
 * method name ( `$this->{$method}()` -> `$this->import_users()` ).
 * Straight line : an assignment of a constant makes its variable known,
 * any other assignment makes it unknown ; a variable assigned anywhere
 * inside a nested statement is unknown after it ( and inside it ).
 */
final class Propagation
{
    /** @param Node[] $stmts @param array<string, Node\Scalar> $known */
    public static function stmts(array &$stmts, array $known): array
    {
        foreach ($stmts as $i => $stmt) {
            if (
                $stmt instanceof Node\Stmt\Expression &&
                $stmt->expr instanceof Node\Expr\Assign &&
                $stmt->expr->var instanceof Node\Expr\Variable &&
                is_string($stmt->expr->var->name)
            ) {
                $stmt->expr->expr = self::expr($stmt->expr->expr, $known);
                $value = $stmt->expr->expr;
                $name = $stmt->expr->var->name;
                if ($value instanceof Node\Scalar\String_ || $value instanceof Node\Scalar\Int_) {
                    $known[$name] = $value;
                } else {
                    unset($known[$name]);
                }
                continue;
            }
            foreach (self::assignedVariables($stmt) as $name) {
                unset($known[$name]);
            }
            $stmts[$i] = self::node($stmt, $known);
        }
        return $known;
    }

    /** fold every known variable below `$node` ( assignment targets excepted ) */
    private static function node(Node $node, array $known): Node
    {
        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class ($known) extends NodeVisitorAbstract {
            public function __construct(private array $known) {}
            public function leaveNode(Node $node)
            {
                if ($node instanceof Node\Expr) {
                    $folded = Propagation::expr($node, $this->known);
                    return $folded === $node ? null : $folded;
                }
                return null;
            }
        });
        return $traverser->traverse([$node])[0];
    }

    public static function expr(Node\Expr $expr, array $known): Node\Expr
    {
        if ($expr instanceof Node\Scalar\InterpolatedString) {
            $text = '';
            foreach ($expr->parts as $part) {
                if ($part instanceof Node\InterpolatedStringPart) {
                    $text .= $part->value;
                } elseif ($part instanceof Node\Expr\Variable && is_string($part->name) && isset($known[$part->name])) {
                    $text .= (string) $known[$part->name]->value;
                } else {
                    return $expr;
                }
            }
            return new Node\Scalar\String_($text, $expr->getAttributes());
        }
        if ($expr instanceof Node\Expr\BinaryOp\Concat) {
            $left = self::constantOf($expr->left, $known);
            $right = self::constantOf($expr->right, $known);
            if ($left !== null && $right !== null) {
                return new Node\Scalar\String_($left . $right, $expr->getAttributes());
            }
            return $expr;
        }
        if (
            ($expr instanceof Node\Expr\MethodCall || $expr instanceof Node\Expr\NullsafeMethodCall || $expr instanceof Node\Expr\StaticCall) &&
            $expr->name instanceof Node\Expr
        ) {
            $name = self::constantOf($expr->name, $known);
            if ($name !== null && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1) {
                $expr->name = new Node\Identifier($name, $expr->name->getAttributes());
            }
            return $expr;
        }
        return $expr;
    }

    private static function constantOf(Node $expr, array $known): ?string
    {
        if ($expr instanceof Node\Scalar\String_ || $expr instanceof Node\Scalar\Int_) {
            return (string) $expr->value;
        }
        if ($expr instanceof Node\Expr\Variable && is_string($expr->name) && isset($known[$expr->name])) {
            return (string) $known[$expr->name]->value;
        }
        return null;
    }

    /** the plain variables assigned anywhere inside a statement */
    private static function assignedVariables(Node $stmt): array
    {
        $names = [];
        foreach ((new NodeFinder())->find([$stmt], fn (Node $n) => true) as $n) {
            $targets = [];
            if ($n instanceof Node\Expr\Assign || $n instanceof Node\Expr\AssignRef || $n instanceof Node\Expr\AssignOp) {
                $targets[] = $n->var;
            } elseif ($n instanceof Node\Stmt\Foreach_) {
                $targets[] = $n->valueVar;
                $targets[] = $n->keyVar;
            } elseif ($n instanceof Node\Stmt\Unset_) {
                $targets = $n->vars;
            }
            foreach ($targets as $target) {
                if ($target instanceof Node\Expr\Variable && is_string($target->name)) {
                    $names[] = $target->name;
                }
            }
        }
        return $names;
    }
}

/**
 * Read the uploaded `source` file from a multipart POST.
 *
 * Returns the file's raw bytes on success, or null if either no file was
 * uploaded under the `source` field or the upload failed (PHP signals the
 * failure mode through `$_FILES['source']['error']`).
 */
function read_uploaded_source(): ?string
{
    if (!isset($_FILES['source'])) {
        return null;
    }
    $info = $_FILES['source'];
    if (!is_array($info) || ($info['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return null;
    }
    $tmp = $info['tmp_name'] ?? '';
    if ($tmp === '' || !is_readable($tmp)) {
        return null;
    }
    $bytes = @file_get_contents($tmp);
    return $bytes === false ? null : $bytes;
}

function uploaded_source_is_blade(): bool
{
    $name = $_FILES['source']['name'] ?? '';
    return is_string($name) && str_ends_with($name, '.blade.php');
}

/**
 * Blade -> plain PHP, or null when the compiler throws. compileString
 * writes nothing, the cache path is only required by the constructor.
 */
function compile_blade(string $template): ?string
{
    $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
    try {
        return $compiler->compileString($template);
    } catch (\Throwable $e) {
        return null;
    }
}

function handle_healthcheck(): void
{
    header('Content-Type: application/json');
    echo json_encode(['healthy' => true]);
}

function handle_to_php_ast(): void
{
    $code = read_uploaded_source();
    if ($code === null) {
        // Match the previous Laravel front's sentinel exactly: the
        // workers + dhscanner.1.parsers loop both already special-case
        // a literal "ERROR" body as "front-side failure, drop this file".
        echo "ERROR";
        return;
    }
    $blade = uploaded_source_is_blade();
    if ($blade) {
        $code = compile_blade($code);
        if ($code === null) {
            echo "ERROR";
            return;
        }
    }

    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    try {
        $ast = $parser->parse($code);
    } catch (Error $e) {
        echo "ERROR";
        return;
    }
    if ($ast === null) {
        echo "ERROR";
        return;
    }

    if ($blade) {
        $ast = bind_unbound_vars($ast);
    }

    // its own pass : the strings it creates must reach StringNormalizer below
    $globals = new NodeTraverser();
    $globals->addVisitor(new NativeGlobalsNormalizer());
    $ast = $globals->traverse($ast);

    // its own pass, before StringNormalizer : it reads and folds the raw string values
    $unroller = new NodeTraverser();
    $unroller->addVisitor(new ConstantLoopUnroller());
    $ast = $unroller->traverse($ast);

    $traverser = new NodeTraverser();
    $traverser->addVisitor(new ViewNameNormalizer());
    $traverser->addVisitor(new StringNormalizer());
    $ast = $traverser->traverse($ast);

    $dumper = new NodeDumper(['dumpPositions' => true]);
    echo $dumper->dump($ast, $code) . "\n";
}

function dispatch(): void
{
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    $uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';

    if ($method === 'GET' && $uri === '/healthcheck') {
        handle_healthcheck();
        return;
    }
    if ($method === 'POST' && $uri === '/to/php/ast') {
        handle_to_php_ast();
        return;
    }

    http_response_code(404);
    header('Content-Type: text/plain');
    echo "not found: {$method} {$uri}\n";
}

dispatch();
return true;
