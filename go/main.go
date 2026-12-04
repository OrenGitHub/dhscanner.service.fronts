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

func main() {

    r := gin.Default()
    r.POST("/to/native/go/ast", toNativeGolangAst)
    r.Run(":8080")
}