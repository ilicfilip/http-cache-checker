// Runs tests/fixtures.json against the Worker engine. Usage: node tests/run.mjs
// The PHP engine runs the same file with: php tests/run.php
import { readFileSync } from 'node:fs';
import { HeaderParser } from '../worker/src/header-parser.js';
import { RuleEngine } from '../worker/src/rule-engine.js';
import { isFingerprinted } from '../worker/src/asset-extractor.js';

const fixtures = JSON.parse(readFileSync(new URL('./fixtures.json', import.meta.url)));
const parser = new HeaderParser();
const engine = new RuleEngine();
const failures = [];

for (const c of fixtures.rules) {
	const parsed = parser.parse(c.headers);
	if (c.cdn_retry !== undefined) parsed.cdn.cache_status_retry = c.cdn_retry;
	const issues = engine.analyze(parsed, c.type, 'https://example.com/x', c.fingerprinted ?? false, c.context ?? {});
	const codes = Object.fromEntries(issues.map((i) => [i.code, i.level]));
	for (const code of c.expect ?? []) if (!(code in codes)) failures.push(`${c.name}: expected ${code}, got [${Object.keys(codes).join(', ')}]`);
	for (const code of c.forbid ?? []) if (code in codes) failures.push(`${c.name}: did not expect ${code}`);
	for (const [code, level] of Object.entries(c.levels ?? {})) if (code in codes && codes[code] !== level) failures.push(`${c.name}: ${code} should be ${level}, is ${codes[code]}`);
	if (c.forbid_any && Object.keys(codes).length) failures.push(`${c.name}: expected no issues, got [${Object.keys(codes).join(', ')}]`);
}
for (const c of fixtures.fingerprint) {
	if (isFingerprinted(c.url) !== c.expect) failures.push(`fingerprint ${c.url}: expected ${c.expect}`);
}

const total = fixtures.rules.length + fixtures.fingerprint.length;
if (failures.length) {
	console.log(`JS: ${failures.length} failure(s) in ${total} cases\n  ${failures.join('\n  ')}`);
	process.exit(1);
}
console.log(`JS: all ${total} cases pass`);
