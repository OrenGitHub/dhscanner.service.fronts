import * as ts from "typescript";

export class Parser {
  private readonly sourceFile: ts.SourceFile;
  private /* immutable */ ast: string = "";
  constructor(readonly filename: string, private readonly sourceCode: string) {
    this.sourceFile =  ts.createSourceFile(
      filename,
      sourceCode,
      ts.ScriptTarget.ES2015,
      true,
      // a `.ts` file is not JSX : `<T>(x) => ..` and `<T>x` are generics / casts there
      /\.(tsx|jsx)$/i.test(filename) ? ts.ScriptKind.TSX : ts.ScriptKind.TS
    );
  }

  private locationize(node: ts.Node) {
    const start = this.sourceFile.getLineAndCharacterOfPosition(node.getStart());
    const end = this.sourceFile.getLineAndCharacterOfPosition(node.getEnd());
    return `[${start.line+1}:${start.character+1}-${end.line+1}:${end.character+1}]`;
  }

  // Type-level syntax. The grammar keeps exactly one thing from a type : the
  // name of a simple type reference ( `req: NextRequest` -> `NextRequest` ).
  // Every other type form ( union, literal, typeof, tuple, mapped, generic
  // arguments, .. ) already maps to `Nothing`, so it is emitted as a bare
  // `AnyKeyword`, and type parameter / argument lists ( `<T extends X>`,
  // `f<T>()` ) are dropped. Declarations that hold only types ( interfaces,
  // `declare` / type-only namespaces ) are dropped, like type aliases.
  private static readonly KEYWORD_TYPES = new Set([
    ts.SyntaxKind.AnyKeyword, ts.SyntaxKind.UnknownKeyword, ts.SyntaxKind.StringKeyword,
    ts.SyntaxKind.NumberKeyword, ts.SyntaxKind.BooleanKeyword, ts.SyntaxKind.UndefinedKeyword,
    ts.SyntaxKind.ObjectKeyword, ts.SyntaxKind.VoidKeyword, ts.SyntaxKind.NeverKeyword,
  ]);

  private isTypeOnlyStatement(stmt: ts.Statement): boolean {
    if (ts.isInterfaceDeclaration(stmt) || ts.isTypeAliasDeclaration(stmt)) return true;
    if (ts.isModuleDeclaration(stmt)) return this.isTypeOnlyModule(stmt);
    return false;
  }

  private isTypeOnlyModule(node: ts.ModuleDeclaration): boolean {
    if (ts.getCombinedModifierFlags(node) & ts.ModifierFlags.Ambient) return true;
    const body = node.body;
    if (!body) return true;
    if (ts.isModuleDeclaration(body)) return this.isTypeOnlyModule(body);
    return (body as ts.ModuleBlock).statements.every((st) => this.isTypeOnlyStatement(st));
  }

  // the `<` .. `>` list of a node's type parameters / arguments, as child indices
  private typeListChildren(node: ts.Node): Set<number> {
    const skip = new Set<number>();
    const list = (node as any).typeParameters ?? (node as any).typeArguments;
    if (!list) return skip;
    const n = node.getChildCount();
    for (let i = 0; i < n; i++) {
      const c = node.getChildAt(i);
      if (c.kind === ts.SyntaxKind.SyntaxList && c.pos === list.pos) {
        skip.add(i);
        if (i > 0 && node.getChildAt(i - 1).kind === ts.SyntaxKind.LessThanToken) skip.add(i - 1);
        if (i < n - 1 && node.getChildAt(i + 1).kind === ts.SyntaxKind.GreaterThanToken) skip.add(i + 1);
      }
    }
    return skip;
  }

  // true when `node` was handled here
  private parseTypeLevel(node: ts.Node): boolean {
    if (ts.isInterfaceDeclaration(node)) return true;
    // `declare function f(): T ;` / `declare const x: T ;` : ambient, types only
    if ((ts.isFunctionDeclaration(node) || ts.isVariableStatement(node) || ts.isClassDeclaration(node) || ts.isEnumDeclaration(node))
        && (ts.getCombinedModifierFlags(node as ts.Declaration) & ts.ModifierFlags.Ambient)) return true;
    if (ts.isModuleDeclaration(node) && this.isTypeOnlyModule(node)) return true;
    // `extends Base` keeps its name ; `implements Core.Container`,
    // `extends mixin(A)` are not a plain name : `any`
    if (ts.isExpressionWithTypeArguments(node)) {
      if (ts.isIdentifier(node.expression)) return false;
      this.ast += 'AnyKeyword' + this.locationize(node) + '()';
      return true;
    }
    if (!ts.isTypeNode(node)) return false;
    if (Parser.KEYWORD_TYPES.has(node.kind)) return false;
    // `( { a } : { a: T } )` : the grammar reads params off an inline type literal
    if (ts.isTypeLiteralNode(node)) return false;
    if (ts.isTypeReferenceNode(node) && ts.isIdentifier(node.typeName)) {
      this.ast += 'TypeReference' + this.locationize(node) + '(';
      this.ast += 'Identifier' + this.locationize(node.typeName) + '(' + node.typeName.getText() + ')';
      this.ast += ')';
      return true;
    }
    this.ast += 'AnyKeyword' + this.locationize(node) + '()';
    return true;
  }

  // `constructor( private readonly svc: Svc )` : a parameter property, it
  // declares and assigns the field `svc`. Its accessibility / readonly
  // modifier is the only mark of that, so it reaches the grammar as a
  // `PublicKeyword` ( the one modifier a parameter accepts there ).
  private static readonly PARAMETER_PROPERTY_MODIFIERS = new Set([
    ts.SyntaxKind.PrivateKeyword, ts.SyntaxKind.ProtectedKeyword, ts.SyntaxKind.ReadonlyKeyword,
  ]);

  private parse(node: ts.Node) {
    if (this.parseTypeLevel(node)) return;
    if (Parser.PARAMETER_PROPERTY_MODIFIERS.has(node.kind) && node.parent && ts.isParameter(node.parent)) {
      this.ast += 'PublicKeyword' + this.locationize(node) + '()';
      return;
    }
    switch (node.kind) {
      // ignore completely:
      // ( deliberately fall-through )
      case ts.SyntaxKind.SemicolonToken:
      case ts.SyntaxKind.TypeKeyword:
      case ts.SyntaxKind.ExportKeyword:
      case ts.SyntaxKind.JSDocComment:
      case ts.SyntaxKind.JsxAttributes:
      case ts.SyntaxKind.CommaToken:
      case ts.SyntaxKind.AsyncKeyword:
      case ts.SyntaxKind.KeyOfKeyword:
      case ts.SyntaxKind.PrivateKeyword:
      case ts.SyntaxKind.CloseBraceToken:
      case ts.SyntaxKind.ReadonlyKeyword:
      case ts.SyntaxKind.TypeAliasDeclaration:
      case ts.SyntaxKind.FirstPunctuation:
      case ts.SyntaxKind.LetKeyword:
      case ts.SyntaxKind.EndOfFileToken:
      case ts.SyntaxKind.ConstKeyword:
      // modifiers that change nothing the analysis reads ( like private / readonly )
      case ts.SyntaxKind.ProtectedKeyword:
      case ts.SyntaxKind.AbstractKeyword:
      case ts.SyntaxKind.OverrideKeyword:
      case ts.SyntaxKind.AccessorKeyword:
        break;
      // `for ( init ; ; )` : a missing condition / incrementor is `true`
      // ( semicolons are not emitted, so the grammar could not tell which
      // part is missing ; the loop is a `while ( cond )` downstream )
      case ts.SyntaxKind.ForStatement: {
        const f = node as ts.ForStatement;
        const filler = (part: ts.Node | undefined, at: ts.Node) => {
          if (part) { this.parse(part); return; }
          this.ast += 'TrueKeyword' + this.locationize(at) + '()';
        };
        this.ast += ts.SyntaxKind[node.kind] + this.locationize(node) + '(';
        for (let i = 0; i < node.getChildCount(); i++) {
          const c = node.getChildAt(i);
          if (c.kind === ts.SyntaxKind.CloseParenToken) {
            filler(f.condition, c);
            filler(f.incrementor, c);
          }
          if (c === f.condition || c === f.incrementor) continue;
          this.parse(c);
        }
        this.ast += ')';
        break;
      }
      // `10n` : an integer like any other ( the lexer reads digits only )
      case ts.SyntaxKind.BigIntLiteral:
        this.ast += 'FirstLiteralToken' + this.locationize(node) + '(' + String(Math.trunc(Number((node as ts.BigIntLiteral).text.replace(/n$/, ''))) || 0) + ')';
        break;
      // `#count` : a field named `count` ( the lexer's identifiers start with a letter )
      case ts.SyntaxKind.PrivateIdentifier:
        this.ast += 'Identifier' + this.locationize(node) + '(' + node.getText().slice(1) + ')';
        break;
      // irreplevant children, but important text !
      // ( deliberately fall-through )
      case ts.SyntaxKind.StringLiteral:
        this.ast += ts.SyntaxKind[node.kind];
        this.ast += this.locationize(node);
        this.ast += '(';
        this.ast += '"' + node.getText().replace(/'/g, "").replace(/"/g, "") + '"';
        this.ast += ')';
        break;
      // Template-literal leaf tokens carry the constant string fragments
      // that sit between the backticks and the `${...}` interpolations
      // (or the whole body, for a no-substitution literal). The TS
      // compiler exposes the cooked content as `.text`; the default
      // branch would emit empty parens because these nodes have no
      // children. Emit `.text` as a STR-token payload so the downstream
      // Happy grammar's templateHead / templateMiddle /
      // lastTemplateToken / exp_template_token rules can lift each
      // fragment into a first-class `Ast.ExpStr` (see
      // `Actions.constStrExp` + `Actions.fstring`). Newlines are folded
      // to spaces so a multi-line template literal doesn't inject a
      // NewLineTrivia into the token stream; quotes are stripped to
      // match the `@STR = "..."` lexer regex, mirroring the
      // StringLiteral case above.
      case ts.SyntaxKind.TemplateHead:
      case ts.SyntaxKind.TemplateMiddle:
      case ts.SyntaxKind.TemplateTail:
      case ts.SyntaxKind.NoSubstitutionTemplateLiteral:
        this.ast += ts.SyntaxKind[node.kind];
        this.ast += this.locationize(node);
        this.ast += '(';
        this.ast += '"' + (node as ts.LiteralLikeNode).text
          .replace(/[\r\n]/g, " ")
          .replace(/'/g, "")
          .replace(/"/g, "") + '"';
        this.ast += ')';
        break;
      case ts.SyntaxKind.Identifier:
        this.ast += ts.SyntaxKind[node.kind];
        this.ast += this.locationize(node);
        this.ast += '(';
        this.ast += node.getText();
        this.ast += ')';
        break;
      // NumericLiteral === FirstLiteralToken (SyntaxKind value 9; the
      // reverse lookup `SyntaxKind[9]` returns "FirstLiteralToken" in
      // TS 5.4.5, which is what the downstream Happy grammar's
      // `exp_int` rule already keys on). The default branch drops the
      // text because the node has no children; recover it here so the
      // parser can build a real `ExpInt` instead of the `888`
      // placeholder. We normalize to a pure decimal integer so the
      // Alex lexer's `@INT = @DIGIT+` regex accepts it -- this handles
      // hex (0x…), scientific (1e3), and separator (1_000) forms
      // uniformly, and preserves the ancient invariant that the
      // grammar sees only digits inside the parens. `NaN` guard so an
      // unparseable literal (shouldn't happen for a valid TS numeric
      // literal, but doesn't cost anything) doesn't emit the string
      // "NaN" and blow up lexing.
      case ts.SyntaxKind.NumericLiteral:
        this.ast += ts.SyntaxKind[node.kind];
        this.ast += this.locationize(node);
        this.ast += '(';
        const asNumber = Number((node as ts.NumericLiteral).text);
        const asInt = Number.isFinite(asNumber) ? Math.trunc(asNumber) : 0;
        this.ast += String(asInt);
        this.ast += ')';
        break;
      // ignore me, but NOT my children:
      // ( deliberately fall-through )
      case ts.SyntaxKind.SyntaxList:
      case ts.SyntaxKind.FirstStatement:
        const n = node.getChildCount();
        const skipped = this.typeListChildren(node);
        // a comma only between children that emit something : an ignored
        // modifier ( `public readonly x` ) must not leave a stray comma
        let emitted = false;
        for (let i=0;i<n;i++) {
          if (skipped.has(i)) continue;
          const start = this.ast.length;
          if (emitted) { this.ast += ','; }
          const afterComma = this.ast.length;
          this.parse(node.getChildAt(i));
          if (this.ast.length === afterComma) { this.ast = this.ast.slice(0, start); }
          else { emitted = true; }
        }
        break;
      default:
        this.ast += ts.SyntaxKind[node.kind];
        this.ast += this.locationize(node);
        this.ast += '(';
        const numchilds = node.getChildCount();
        const skip = this.typeListChildren(node);
        for (let i=0;i<numchilds;i++) {
          if (skip.has(i)) continue;
          const childi = node.getChildAt(i);
          this.parse(childi);
        }
        this.ast += ')';
    }
  }

  private clean() {
    return this.ast
      .replace(/,\)/g, ")")
      .replace(/\(,/g, "(")
      .replace(/,CloseParenToken/g, "CloseParenToken")
      .replace(/,+/g, ",")
      .replace(/,$/, "");
  }

  public run() {
    const numchilds = this.sourceFile.getChildCount();
    for (let i=0;i<numchilds;i++) {
      const childi = this.sourceFile.getChildAt(i);
      this.parse(childi);
    }
    const cleaned = this.clean();
    // a file of types only ( see parseTypeLevel ) is still a valid program
    return cleaned === '' ? 'EmptyStatement[1:1-1:1]()' : cleaned;
  }
}
