// A small website. It listens on the port of this server.
const express = require('express');

const app = express();
app.get('/', (request, response) => response.send('<h1>It works</h1><p>Change index.js to build your site.</p>'));

const port = process.env.SERVER_PORT || 3000;
app.listen(port, '0.0.0.0', () => console.log(`Listening on port ${port}`));
