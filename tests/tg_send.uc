// feeds Telegram updates to the bot handler: one message per argument,
// "cb:<data>" sends a button press instead
import * as sg from 'smsgate.common';
import * as tg from 'smsgate.telegram';

let C = sg.config();
let id = 1000;
for (let a in ARGV) {
	let chat = 111;
	let m = match(a, /^@([0-9]+) (.*)$/s);
	if (m) { chat = int(m[1]); a = m[2]; }
	if (index(a, 'cb:') == 0)
		tg.handle_update(C, { update_id: id++, callback_query: { id: `q${id}`, from: { id: chat }, data: substr(a, 3), message: { message_id: 1, chat: { id: chat } } } });
	else
		tg.handle_update(C, { update_id: id++, message: { message_id: id, chat: { id: chat }, from: { id: chat }, text: a } });
}
