const fs = require('fs');
const path = require('path');
const multer = require('multer');
const espree = require('espree');
const esprima = require('esprima');
const express = require('express');
const winston = require('winston');
const babel = require('@babel/core');

const app = express()
const port = 3000

const upload = multer();

// espree ( ESLint's parser ) parses current ECMAScript ; esprima 4 stops at
// ES2017 ( no object spread, no `?.` ). The grammar downstream was written
// against esprima's output, so the espree tree is re-emitted in esprima's
// shape ( see `esprimaShape` ). JSX stays off : it goes through the babel
// fallback below, as before.
const parseModule = (code) => espree.parse(code, { ecmaVersion: 'latest', sourceType: 'module', loc: true });
const parseScript = (code) => espree.parse(code, { ecmaVersion: 'latest', sourceType: 'script', loc: true, ecmaFeatures: { globalReturn: true } });

// esprima's key order per node type, learned once from esprima itself on
// a sample that covers the ES2017 node types ( esprima-sample.js ).
const ORDER = {};
const learn = (node) => {
  if (Array.isArray(node)) return node.forEach(learn);
  if (node === null || typeof node !== 'object') return;
  if (node.type && !ORDER[node.type]) ORDER[node.type] = Object.keys(node);
  Object.values(node).forEach(learn);
};
learn(esprima.parseModule(fs.readFileSync(path.join(__dirname, 'esprima-sample.js'), 'utf8'), { loc: true }));

// re-emit in esprima's shape :
// * keys in esprima's order for that node type, keys esprima never had
//   ( acorn `start` / `end` / `range`, `directive`, `optional`, an empty
//   import `attributes` list ) dropped,
//   `loc` last ;
// * nodes esprima never had are unwrapped to their meaning :
//   `ChainExpression` ( `a?.b` ) -> its expression ( `a.b` ).
const DROPPED = new Set(['start', 'end', 'range', 'loc', 'directive', 'optional']);
const esprimaShape = (node) => {
  if (Array.isArray(node)) return node.map(esprimaShape);
  if (typeof node === 'bigint') return node.toString();
  if (node === null || typeof node !== 'object') return node;
  if (node.type === 'ChainExpression') return esprimaShape(node.expression);
  const keys = Object.keys(node).filter((k) => !DROPPED.has(k) && !(k === 'attributes' && Array.isArray(node[k]) && node[k].length === 0));
  const order = ORDER[node.type] || [];
  keys.sort((k1, k2) => {
    const i1 = order.indexOf(k1), i2 = order.indexOf(k2);
    return (i1 < 0 ? order.length : i1) - (i2 < 0 ? order.length : i2);
  });
  const out = {};
  for (const k of keys) out[k] = esprimaShape(node[k]);
  if (node.loc) out.loc = { start: node.loc.start, end: node.loc.end };
  return out;
};

const logger = winston.createLogger({
    level: 'info',
    format: winston.format.combine(
      winston.format.timestamp({ format: 'DD/MM/YYYY ( HH:mm:ss )' }),
      winston.format.printf(({ timestamp, level, message }) => {
        return `[${timestamp}] [${level.toUpperCase()}]: ${message}`;
      })
    ),
    transports: [new winston.transports.Console()]
});

app.get('/healthcheck', (req, res) => {
  res.json({ 'healthy': true })
})

app.post('/to/esprima/js/ast', upload.single('source'), (req, res) => {
  sourceCode = `${req.file.buffer}`
  let ast;
  try {
    ast = parseModule(sourceCode);
  }
  catch (error) {
    try {
      ast = parseScript(sourceCode);
    }
    catch (error) {
      try {
        const transpiled = babel.transformSync(sourceCode,{presets:['@babel/preset-react']}).code;
        logger.info(`code: >>>${transpiled}<<<`);
        ast = parseModule(transpiled)
      } catch (error) {
        logger.warn(`parse error: ${req.file.originalname}`)
        ast = { status: "FAIL" };
      }
    }
  }

  res.send(`${JSON.stringify(esprimaShape(ast))}`)
})

app.listen(port, () => {
  console.log(`Express server listening on port ${port}`)
})
