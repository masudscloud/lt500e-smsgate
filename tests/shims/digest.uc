// test shim for the OpenWrt 'digest' ucode module
import * as fs from 'fs';
export function sha256(s) {
	let r = fs.readfile('/dev/urandom', 4); let f = sprintf('/tmp/smsgate-test/dg.%d%d%d', ord(r,0), ord(r,1), ord(r,2));
	fs.writefile(f, s);
	let p = fs.popen(`sha256sum ${f}`, 'r'); let o = p.read('all'); p.close(); fs.unlink(f);
	return substr(o, 0, 64);
}
