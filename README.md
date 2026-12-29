# Apps

For everybody who runs a bot, a website or another program on a panel made for games: one page, "App", with the code, the settings, the packages
and the reason when it stops.

Made by [Zrzur](https://zrzur.com), part of [Bloxent](https://github.com/bloxent): extensions and a new look for Pterodactyl v2.

![A running bot: its language, start file, last deploy and the code from Git](art/page.webp)

## What you get

- **State at a glance**: running, stopped or crashing, how often it started again by itself, language, start file, last deploy. Known faults are said in plain
  words with the line of the console that shows them (missing module, port in use, privileged intents, wrong token, syntax error, memory, disk and more).
- **Code from Git** over https, public or private. Before anything is written you see which files are added, changed and removed. **Files you changed on the
  server are kept** unless you tick them, and whatever is replaced or removed is saved first in `.appsx/before-<date>.tar.gz` (the last five). `.env`,
  `node_modules`, `.local` and the folders of the panel's other extensions are never taken from or removed by a repository. Every earlier version is one press away.
- **Automatic deploys** by webhook (GitHub, GitLab, Gitea) or by time.
- **Settings (.env)** as a form. Secret values stay hidden; the names in `.env.example` that are still empty are shown before you start.
- **Packages** with npm, pnpm, yarn, bun, pip and composer: add, remove, update, install again, and `npm`/`pnpm`/`composer audit`.
- **Start file** chosen from what is there, and ready starts for npm start, Next, Nuxt, Uvicorn, Gunicorn, Flask and Django.
- **Templates** for an empty server, one press each: Zrzur bot (JavaScript with @zrzur/sdk, Python without any package), Express, Flask, static site. The files are written, the packages
  installed, the token asked for in a hidden field and the program started; at the end the page says it is online, or what is still missing. A template the server
  cannot run is shown last and says why.
- **Told in Zrzur** (with the extension Zrzur Bot): a deploy failed, a program keeps crashing, and, if switched on, a deploy is done. Also as an event for channels.

Seven languages: English, Arabic, German, French, Spanish, Russian, Chinese.

## Every feature in pictures

### Connect your code from Git

The address and the branch of your repository, and whether new commits are deployed by themselves.

![The code tab with the repository and its history](art/code.webp)

### See what will change before it happens

New, changed and removed files are listed. Files you edited on the server stay unless you tick them.

![What a deploy will change, with one file edited on the server](art/preview.webp)

### Fill in the values of your program

The values it reads are listed, with the ones still empty.

![The settings tab with the values of the program](art/settings.webp)

### Manage packages

See the packages of your program and add or remove them.

![The packages tab](art/packages.webp)

### Choose how it starts

The language, the start file and the command.

![The start tab](art/start.webp)

### In Arabic and on a phone

<img src="art/arabic.webp" width="66%" alt="The app page in Arabic, from right to left"> <img src="art/phone.webp" width="26%" alt="The app page on a phone">

## Install

You need Pterodactyl v2.

**In the panel.** Download the `.pteroext` file of the [newest release](https://github.com/bloxent/apps/releases/latest). In the admin area open **Extensions**, press **Install**,
choose the file and tick **Enable after install**. For an update do the same with the newer file; the panel asks before it replaces the old one.

**With one press.** Our page [Bloxent](https://github.com/bloxent/bloxent#install) in the admin area lists all our extensions, installs and updates them, and goes back when
you do not like a version. You bring it into the panel once.

**With one line.** [blx](https://github.com/bloxent/bloxent) is our tool for the machine the panel runs on. It installs, updates and takes back:

    blx install https://github.com/bloxent/apps

The queue worker and the scheduler of the panel have to run, as the panel itself needs them.

## How packages are installed

Wings offers no way to run a command beside a server. So for one run the panel **replaces the start line of the server** with the install command, starts the
server, reads the result from the console, puts the start line back and ends the container. The command runs inside the server's own container, with its image,
limits and files, exactly where the program runs. If the panel is interrupted, its scheduler puts the start line back. The server is therefore stopped for the
time of an install. This needs an image that runs the start line with a shell, as the usual Pterodactyl images do. "Install packages after a deploy" can be
switched off.

## Git

The panel speaks the Git protocol itself (version 2 over https). No git program, no shell, and a token is only ever a request header: it is in no process list
and in no file on any server. It is stored encrypted, never sent back to the browser, and forgotten when the address changes.

## Settings

Admin, Extensions, Apps.

| Setting | At first | What it does |
|---|---|---|
| Install packages after a deploy | on | See above |
| Minutes an install may take | 10 | Then it is ended |
| Shortest time between two looks | 15 | For deploys by time |
| More eggs that run apps | empty | Egg names, only needed without Plans |
| Git hosts in your own network | empty | Origins such as `http://git.lan:3000` that may be reached although private. Everybody who may bring code can ask them |

The page appears for eggs with `MAIN_FILE`, `PY_FILE`, `BOT_JS_FILE`, `BOT_PY_FILE`, `NODE_PACKAGES` or `PY_PACKAGES`, and for Node, Python, Bun, Deno, Go, PHP,
.NET, Dart and Elixir images. With the extension **Plans** you decide per group of eggs (at first: bots and web), and how many automatic deploys a day, and whether
private repositories, packages and starters are included.

## Rights

The owner and administrators may do everything. A subuser needs our right **and** the panel's rights it leans on:

| Right | Also needs |
|---|---|
| `ext.apps.view` | nothing (the console lines only with `control.console`, files only with `file.read-content`) |
| `ext.apps.code` | file read, create, update, delete, archive; to restart also start and stop |
| `ext.apps.settings` | file read, create, update |
| `ext.apps.secrets` | file read |
| `ext.apps.packages` | file create, update, start, stop |
| `ext.apps.start` | startup read and update |

An automatic deploy runs in the name of the person who switched it on and stops working when that person loses the rights.

## What leaves your panel

Only requests to the repository address a person typed (https; private networks are refused, redirects are not followed, the checked address is the one used).
The install itself runs in the server's container and reaches the package registries, as the egg does. Nothing goes to us.

## Limits

- A repository up to 40 MB download, 60 MB of files, 8000 files. Links and submodules are left out. Git LFS files arrive as their pointer files.
- At most 700 existing files are compared in one deploy.
- A file you changed here that the repository did not change stays, is listed, and is replaced only when you tick it. It is recognised by its size or its time.
- The first deploy onto a server with files treats differing files as yours: they stay unless ticked.
- Restarts are counted once a minute, so very fast loops are counted roughly.
- Webhooks: GitLab sends the secret itself instead of a signature, as GitLab does everywhere. What is deployed is always read anew from the branch, so an old
  call sent again cannot bring back an old version.
- The two bot templates were tried here only with a wrong token: with a real bot they were not. The Python one follows the protocol example of the Zrzur SDK.
- GitHub, GitLab and Gitea themselves were not tried here, only `git http-backend`, which speaks the same protocol.
- Subusers who may change files or packages can run code on the server, as with the panel's file manager.

## Remove it

    blx remove apps

No file of a server is touched. A running install is the only thing that changes a start line, and it puts it back itself; remove the extension when no install runs.
What it kept about each server and the list of its runs stay in the panel's database, as with every extension of the panel. `DROP TABLE appsx_jobs, appsx_apps;` and `DELETE FROM migrations WHERE migration LIKE '%_create_appsx_tables';` remove them.

## Build and test

    tests/run.sh <panel> [part...]

The extension has to be installed on that test panel, whose Compose project is `<panel>`. The script builds the two small server images, starts a Git server of
its own, makes its servers, asks every route as guest, stranger, subuser and administrator, runs real deploys through Wings and takes everything away again.
Parts: units rights deploy hook private env packages python starters large many zrzur ssrf. A part may wait for a busy computer; run them in groups that stay under 20 minutes.

## Made by Zrzur

This is part of [Bloxent](https://github.com/bloxent), a volunteer project by [Zrzur](https://zrzur.com), the open-source group chat for friends and communities.
Questions and wishes: the issues here, or the [Zrzur server](https://zrzur.cc/zrzur).

## Licence

[PolyForm Perimeter 1.0.0](LICENSE). Copyright (c) 2026 [Zrzur](https://zrzur.com). In plain words (the licence itself is what counts):

- You may use it for free, also on a panel you earn money with.
- You may read the code, change it for yourself, and send changes back.
- You may not sell it, sell a changed version, or offer something in its place, not even for free.
- The notice with our name stays in every copy.
- Parts that came from others keep their own licence. They are named in the file.

The source is open to read; it is not "open source" in the sense of the Open Source Initiative, because of the third point.

The line "Bloxent by Zrzur" has to stay visible. Where it is removed or hidden, the extensions of Bloxent stop until it is back. The panel, its servers and its files are not touched, and nothing is sent to us. Other changes to the code are allowed as the license says.
