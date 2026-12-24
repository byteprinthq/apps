// A Zrzur bot with the command /ping. Create a bot under zrzur.com, Developers, add it to your server,
// then put its token into Settings as ZRZUR_BOT_TOKEN and its id as ZRZUR_BOT_ID.
import { Client, Events, GatewayIntentBits, REST, Routes } from '@zrzur/sdk/bot';

try { process.loadEnvFile(); } catch {}

const { ZRZUR_BOT_TOKEN: token, ZRZUR_BOT_ID: id } = process.env;
if (!token || !id) {
    console.error('Error: ZRZUR_BOT_TOKEN or ZRZUR_BOT_ID is empty. Fill them in under Settings.');
    process.exit(1);
}

try {
    await new REST().setToken(token).put(Routes.applicationCommands(id), { body: [{ name: 'ping', description: 'Replies with Pong!' }] });
} catch (error) {
    if (error.status !== 401) throw error;
    console.error('Error: the bot token was refused. Put the current token under Settings.');
    process.exit(1);
}

const client = new Client({ intents: [GatewayIntentBits.Guilds] });
client.on(Events.ClientReady, (ready) => console.log(`Signed in as ${ready.user.tag}`));
client.on(Events.InteractionCreate, async (interaction) => {
    if (interaction.isChatInputCommand() && interaction.commandName === 'ping') await interaction.reply('Pong!');
});
await client.login(token);
