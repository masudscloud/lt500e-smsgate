// test shim for the OpenWrt 'uci' ucode module: backed by a JSON file
import * as fs from 'fs';
const P = getenv('SMSGATE_UCI') ?? '/tmp/smsgate-test/uci.json';
function load() { let s = fs.readfile(P); return s ? json(s) : {}; }
function save(d) { fs.writefile(P, sprintf('%J', d)); }
export function cursor() {
	return {
		get_all: (cfg, sec) => { let d = load(); return d[cfg]?.[sec]; },
		get: (cfg, sec, opt) => { let d = load(); return d[cfg]?.[sec]?.[opt]; },
		set: (cfg, sec, opt, val) => { let d = load(); d[cfg] ??= {}; d[cfg][sec] ??= {}; d[cfg][sec][opt] = val; save(d); return true; },
		foreach: (cfg, typ, cb) => { let d = load(); for (let k, v in d[cfg] ?? {}) if (v['.type'] == typ) cb(v); return true; },
		commit: () => true, load: () => true, unload: () => true,
		changes: () => ({}),
		delete: (cfg, sec, opt) => { let d = load(); if (opt) delete d[cfg][sec][opt]; else delete d[cfg][sec]; save(d); return true; }
	};
}
