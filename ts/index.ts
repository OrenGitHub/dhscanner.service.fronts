import express, { Express, Request, Response } from 'express';
import multer from 'multer';
import { Parser } from './parser';

const app: Express = express();
const port = 3000;
const upload = multer();

app.get('/healthcheck', (req: Request, res: Response) => {
  res.json({ 'healthy': true });
});

app.post('/to/native/ts/ast', upload.single('source'), (req: Request, res: Response) => {
  if (req.file === undefined) {
    res.send({ status: 'FAIL' })
  } else {
    // the real name : the script kind ( TS vs TSX ) depends on the extension
    const parser = new Parser(req.file.originalname ?? 'source.ts', `${req.file.buffer}`);
    const ast = parser.run();
    res.send(ast);
  }
});

app.listen(port, () => {
  console.log(`Express server listening on port ${port}`)
});
