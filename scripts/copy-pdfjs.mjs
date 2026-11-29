/*
 | Copies the PDF.js worker, character maps, standard fonts and decoders out of
 | node_modules into public/vendor/pdfjs, where the on-site document reader
 | (resources/js/document-reader.js) loads them only on a reader page
 | (App\Constants\DocumentViewer::VENDOR_PATH). Run as part of `npm run build`.
 */
import { cpSync, mkdirSync, existsSync, rmSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const source = resolve(root, 'node_modules/pdfjs-dist');
const target = resolve(root, 'public/vendor/pdfjs');

if (!existsSync(source)) {
    console.error('pdfjs-dist is not installed; run npm install first.');
    process.exit(1);
}

rmSync(target, { recursive: true, force: true });
mkdirSync(target, { recursive: true });
cpSync(resolve(source, 'build/pdf.worker.min.mjs'), resolve(target, 'pdf.worker.min.mjs'));
for (const folder of ['cmaps', 'standard_fonts', 'wasm']) {
    cpSync(resolve(source, folder), resolve(target, folder), { recursive: true });
}
cpSync(resolve(source, 'LICENSE'), resolve(target, 'LICENSE'));
console.log('PDF.js assets copied to public/vendor/pdfjs');
