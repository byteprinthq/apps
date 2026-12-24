// Shows the files of the folder "public" as a website. No packages needed.
const http = require('node:http');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, 'public');
const types = { '.html': 'text/html; charset=utf-8', '.css': 'text/css', '.js': 'text/javascript', '.json': 'application/json', '.png': 'image/png', '.jpg': 'image/jpeg', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.txt': 'text/plain; charset=utf-8' };

const port = process.env.SERVER_PORT || 3000;
http.createServer((request, response) => {
    let asked;
    try {
        asked = decodeURIComponent(request.url.split('?')[0]);
    } catch {
        asked = '/';
    }
    // Never a file outside of public.
    let file = path.join(root, path.normalize('/' + asked));
    if (asked.endsWith('/')) file = path.join(file, 'index.html');
    fs.realpath(file, (error, real) => {
        if (error || !real.startsWith(root + path.sep)) return response.writeHead(404).end('Not found');
        response.writeHead(200, { 'Content-Type': types[path.extname(real)] || 'application/octet-stream' });
        fs.createReadStream(real).on('error', () => response.end()).pipe(response);
    });
}).listen(port, '0.0.0.0', () => console.log(`Listening on port ${port}`));
