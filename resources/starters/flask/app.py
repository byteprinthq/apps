# A small website. It listens on the port of this server.
import os

from flask import Flask

app = Flask(__name__)


@app.get("/")
def home():
    return "<h1>It works</h1><p>Change app.py to build your site.</p>"


if __name__ == "__main__":
    app.run(host="0.0.0.0", port=int(os.environ.get("SERVER_PORT", "8000")))
