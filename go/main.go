package main

import (
    "fmt"
    "io/ioutil"
    "net/http"
    "go/parser"
    "go/token"
    "go/ast"
    "bytes"
    "regexp"
    "strings"
    "strconv"
    "encoding/json"
    "github.com/gin-gonic/gin"
)

// every literal value is printed by ast.Fprint as one Go quoted string, to the
// end of its line : "\"x\"" , "`x`" , "'\"'" ; the parsers lexer wants plain
// "x" , so drop quotes, backslashes and backticks inside it
func cleanup_values(original string) string {
    value := regexp.MustCompile(`(?m)Value: "(.*)"$`)
    return value.ReplaceAllStringFunc(original, func(match string) string {
        content := match[len(`Value: "`):len(match)-1]
        content = strings.ReplaceAll(content, `"`, "")
        content = strings.ReplaceAll(content, "\\", "")
        content = strings.ReplaceAll(content, "`", "")
        return fmt.Sprintf("Value: \"%s\"", content)
    })
}

func cleanup(treeRaw string) string {

    tree := cleanup_values(treeRaw)
    removeLineNumbers := regexp.MustCompile(`(?m)^\s*\d+  `)
    treeWithoutLineNumbers := removeLineNumbers.ReplaceAllString(tree, "")
    removeIndentingDots := regexp.MustCompile(`(?m)^(\.  )*`)
    return removeIndentingDots.ReplaceAllStringFunc(treeWithoutLineNumbers, func(match string) string {
        numDots := strings.Count(match, ".  ")
        return strings.Repeat("    ", numDots)
    })
}

func toNativeGolangAst(c *gin.Context) {

    file, _, err := c.Request.FormFile("source")
    if err != nil {
        c.String(http.StatusBadRequest, "no file was sent")
        return
    }
    defer file.Close()

    content, err := ioutil.ReadAll(file)
    if err != nil {
        c.String(http.StatusInternalServerError, "failed to read file content")
        return
    }

    // the types declared in the other files of the package ( optional )
    if siblings := c.Request.FormValue("go_siblings"); siblings != "" {
        content = withSiblings(content, siblings)
    }

    fset := token.NewFileSet()
    // no ( deprecated ) object resolution : with it, ast.Fprint prints an ident
    // seen before as a back reference *(obj @ N) instead of the ident itself
    tree, err := parser.ParseFile(fset, "example.go", content, parser.AllErrors|parser.SkipObjectResolution)
    if err != nil {
        c.String(http.StatusInternalServerError, "failed to parse golang file")
        return
    }

    var buf bytes.Buffer
    ast.Fprint(&buf, fset, tree, nil)
    result := buf.String()

    c.String(http.StatusOK, cleanup(result))
}

// ------------------------------------------------------------------------
// Go same package sibling files.
//
// The methods of a type and the type itself can sit in different files of
// one package : `type mailer struct { client *smtp.Client }` in mailer.go,
// `func (m mailer) Send(..) { m.client.Mail(..) }` in send.go. The
// parsers see one file at a time, so the worker first asks each file's
// declarations ( /to/native/go/decls ), then sends each file the type
// declarations of its package's other files ( `go_siblings` ). They are
// appended to the end of the file, past its last line, so no location of the
// file itself moves, with the imports they use on the package clause line.
// ------------------------------------------------------------------------

type goImport struct {
    Name string `json:"name"`
    Path string `json:"path"`
}

type goDecls struct {
    Package string     `json:"package"`
    Types   []string   `json:"types"`
    Names   []string   `json:"names"`
    Imports []goImport `json:"imports"`
}

// the name a package is used by in the file : its explicit name, else the
// last path element ( `gopkg.in/yaml.v3` -> yaml, `x/go-github/v93` -> github )
func importName(spec *ast.ImportSpec, p string) string {
    if spec.Name != nil {
        return spec.Name.Name
    }
    parts := strings.Split(p, "/")
    name := parts[len(parts)-1]
    if len(parts) > 1 && regexp.MustCompile(`^v[0-9]+$`).MatchString(name) {
        name = parts[len(parts)-2]
    }
    name = strings.Split(name, ".")[0]
    name = strings.TrimPrefix(name, "go-")
    return strings.ReplaceAll(name, "-", "")
}

func declsOf(content []byte) (goDecls, error) {
    fset := token.NewFileSet()
    tree, err := parser.ParseFile(fset, "example.go", content, parser.SkipObjectResolution)
    if err != nil {
        return goDecls{}, err
    }
    decls := goDecls{Package: tree.Name.Name, Types: []string{}, Names: []string{}, Imports: []goImport{}}
    file := fset.File(tree.Pos())
    for _, spec := range tree.Imports {
        p, err := strconv.Unquote(spec.Path.Value)
        if err != nil {
            continue
        }
        decls.Imports = append(decls.Imports, goImport{Name: importName(spec, p), Path: p})
    }
    for _, decl := range tree.Decls {
        gen, ok := decl.(*ast.GenDecl)
        if !ok || gen.Tok != token.TYPE {
            continue
        }
        for _, spec := range gen.Specs {
            ts := spec.(*ast.TypeSpec)
            start, end := file.Offset(ts.Pos()), file.Offset(ts.End())
            decls.Types = append(decls.Types, "type "+string(content[start:end]))
            decls.Names = append(decls.Names, ts.Name.Name)
        }
    }
    return decls, nil
}

func toGolangDecls(c *gin.Context) {
    file, _, err := c.Request.FormFile("source")
    if err != nil {
        c.String(http.StatusBadRequest, "no file was sent")
        return
    }
    defer file.Close()
    content, err := ioutil.ReadAll(file)
    if err != nil {
        c.String(http.StatusInternalServerError, "failed to read file content")
        return
    }
    decls, err := declsOf(content)
    if err != nil {
        c.String(http.StatusInternalServerError, "failed to parse golang file")
        return
    }
    c.JSON(http.StatusOK, decls)
}

// `content` with the sibling types it does not declare itself ; unchanged
// when anything does not fit
func withSiblings(content []byte, siblings string) []byte {
    var sib goDecls
    if json.Unmarshal([]byte(siblings), &sib) != nil {
        return content
    }
    own, err := declsOf(content)
    if err != nil || own.Package != sib.Package {
        return content
    }
    declared := map[string]bool{}
    for _, n := range own.Names {
        declared[n] = true
    }
    imported := map[string]bool{}
    for _, i := range own.Imports {
        imported[i.Name] = true
    }
    var types []string
    for i, t := range sib.Types {
        if i < len(sib.Names) && !declared[sib.Names[i]] {
            types = append(types, t)
        }
    }
    if len(types) == 0 {
        return content
    }
    var imports []string
    for _, i := range sib.Imports {
        if i.Name == "_" || i.Name == "." || imported[i.Name] || !regexp.MustCompile(`^[A-Za-z_][A-Za-z0-9_]*$`).MatchString(i.Name) {
            continue
        }
        imported[i.Name] = true
        imports = append(imports, i.Name+" "+strconv.Quote(i.Path))
    }

    // the package clause ends its line : the imports go right after it
    fset := token.NewFileSet()
    tree, err := parser.ParseFile(fset, "example.go", content, parser.PackageClauseOnly)
    if err != nil {
        return content
    }
    at := fset.File(tree.Pos()).Offset(tree.Name.End())
    var out bytes.Buffer
    out.Write(content[:at])
    if len(imports) > 0 {
        out.WriteString("; import ( " + strings.Join(imports, "; ") + " )")
    }
    out.Write(content[at:])
    out.WriteString("\n\n" + strings.Join(types, "\n\n") + "\n")
    return out.Bytes()
}

func main() {

    r := gin.Default()
    r.POST("/to/native/go/ast", toNativeGolangAst)
    r.POST("/to/native/go/decls", toGolangDecls)
    r.Run(":8080")
}