#!/usr/bin/env bash
# The repositories tests/panel.php expects, in ./repos. Then: python gitserve.py repos 18765
set -e; cd "$(dirname "$0")"; rm -rf repos work; mkdir repos work
begin() { git init -q -b main "work/$1"; cd "work/$1"; git config user.email dev@example.test; git config user.name "Test Dev"; git config core.autocrlf false; }
keep() { git add -A; git commit -qm "$1"; }
begin node-app
printf '{\n  "name": "greeter",\n  "private": true,\n  "scripts": { "start": "node index.js" },\n  "dependencies": { "ms": "2.1.3" }\n}\n' > package.json
printf "const ms = require('ms');\ntry { process.loadEnvFile(); } catch {}\nconsole.log('Ready: greeter v1, waits ' + ms('2 days'));\nsetInterval(() => {}, 1000);\n" > index.js
printf 'GREETER_TOKEN=\nGREETING=hello\n' > .env.example
mkdir lib; for i in $(seq 1 30); do printf 'module.exports = %s;\n// %s\n' "$i" "$(seq 1 40 | tr '\n' ' ')" > lib/part$i.js; done
printf 'readme\n' > README.md
keep "First version"
git checkout -qb v2; sed -i 's/greeter v1/greeter v2/' index.js; echo 'module.exports = 2;' > lib/added.js; git rm -q lib/part1.js; sed -i 's/readme/readme two/' README.md; keep "Greet faster"
git checkout -qb broken; printf "console.log('oops'\n" > index.js; keep "Broken on purpose"
git checkout -qb missing main; printf "require('not-there');\n" > index.js; keep "Needs a module nobody listed"
git checkout -q main; cd ../..
begin py-app
printf 'six==1.17.0\n' > requirements.txt
printf 'import time\nimport six\n\nprint("Ready: py v1 " + six.__version__, flush=True)\nwhile True:\n    time.sleep(1)\n' > app.py
keep "Python first version"; cd ../..
# 5,000 files with long names, for the timing.
begin large
for d in $(seq 1 50); do mkdir "a-folder-with-a-rather-long-name-$d"; for f in $(seq 1 100); do echo "module.exports = $d$f;" > "a-folder-with-a-rather-long-name-$d/a-module-whose-name-goes-on-and-on-$f.js"; done; done
printf "console.log('Ready');\n" > index.js
keep "Five thousand files with names long enough to show how a list breaks them"; cd ../..
git clone -q --bare work/large repos/large.git
git clone -q --bare work/node-app repos/node-app.git; git clone -q --bare work/py-app repos/py-app.git; git clone -q --bare work/py-app repos/private-py.git
