#!/usr/bin/env node
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { inflateRawSync } from 'node:zlib';

/**
 * Reproduces every file of the 3D asset store that comes out of an archive (Moto3DAssetCatalog-1.0.0.json, records whose
 * source.archive is set): downloads each archive once from source.file_url (direct, or the signed link a Kenney page gives
 * by its download-link answer), holds it to archive.sha256 and archive.bytes, reads the member and the licence member out of
 * the zip in this script (no unzip tool, no path taken from the archive), and holds them to the record (sha256 and bytes of
 * the file; sha256 of the licence text with LF line ends). Without --write it compares with the files under --root and
 * changes nothing; with --write it writes the members there. The archive is data: nothing in it is run.
 *
 * Usage: node scripts/moto3d-assets/fetch-archives.mjs --work=<download dir> [--root=<asset root>] [--only=<id prefix>] [--write] [--catalog=<file>]
 * Exit code 0 when every record holds, 1 otherwise.
 */

/** @var {string} */
const REPO = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

/**
 * @param {string[]} argv
 * @return {{work:string|null, root:string, only:string, write:boolean, catalog:string}}
 */
function options(argv) {
    const value = (name) => {
        const found = argv.find((arg) => arg.startsWith(`--${name}=`));
        return found ? found.slice(name.length + 3) : null;
    };
    return {
        work: value('work'),
        root: value('root') || join(REPO, 'public', 'assets', 'moto3d', 'assets'),
        only: value('only') || '',
        write: argv.includes('--write'),
        catalog: value('catalog') || join(REPO, 'resources', 'ai', 'moto', '3d', 'Moto3DAssetCatalog-1.0.0.json'),
    };
}

/**
 * @param {Uint8Array} bytes
 * @return {string} "sha256:" and the hex digest
 */
function sha(bytes) {
    return `sha256:${createHash('sha256').update(bytes).digest('hex')}`;
}

/**
 * @param {Uint8Array} bytes
 * @return {string} the hash of a text with every line end written as LF (the rule of a licence file)
 */
function textSha(bytes) {
    return sha(Buffer.from(Buffer.from(bytes).toString('latin1').replace(/\r\n/g, '\n').replace(/\r/g, '\n'), 'latin1'));
}

/**
 * @param {Uint8Array} zip
 * @param {string} name
 * @return {Uint8Array} the member of that name, inflated
 * @throws {Error} when the zip has no such member or one this reader cannot read
 */
function member(zip, name) {
    const view = new DataView(zip.buffer, zip.byteOffset, zip.byteLength);
    let end = -1;
    for (let at = zip.length - 22; at >= Math.max(0, zip.length - 65557); at--) {
        if (view.getUint32(at, true) === 0x06054b50) { end = at; break; }
    }
    if (end < 0) throw new Error('not a zip (no end of central directory)');
    const entries = view.getUint16(end + 10, true);
    let at = view.getUint32(end + 16, true);
    for (let i = 0; i < entries; i++) {
        if (view.getUint32(at, true) !== 0x02014b50) throw new Error('broken central directory');
        const method = view.getUint16(at + 10, true);
        const packed = view.getUint32(at + 20, true);
        const size = view.getUint32(at + 24, true);
        const nameLength = view.getUint16(at + 28, true);
        const extra = view.getUint16(at + 30, true);
        const comment = view.getUint16(at + 32, true);
        const local = view.getUint32(at + 42, true);
        const entry = Buffer.from(zip.subarray(at + 46, at + 46 + nameLength)).toString('utf8');
        at += 46 + nameLength + extra + comment;
        if (entry !== name) continue;
        if (packed === 0xffffffff || size === 0xffffffff) throw new Error(`${name}: zip64 is not read here`);
        if (view.getUint32(local, true) !== 0x04034b50) throw new Error(`${name}: broken local header`);
        const start = local + 30 + view.getUint16(local + 26, true) + view.getUint16(local + 28, true);
        const data = zip.subarray(start, start + packed);
        const out = method === 0 ? data : method === 8 ? new Uint8Array(inflateRawSync(data)) : null;
        if (!out) throw new Error(`${name}: compression method ${method} is not read here`);
        if (out.length !== size) throw new Error(`${name}: ${out.length} bytes inflated, the zip says ${size}`);
        return out;
    }
    throw new Error(`the archive has no member ${name}`);
}

/**
 * @param {object} archive source.archive of a record
 * @param {string} url source.file_url
 * @param {string} file where the archive is kept
 * @return {Promise<Uint8Array>} the archive, held to its sha256 and length
 */
async function archiveOf(archive, url, file) {
    if (existsSync(file)) {
        const kept = new Uint8Array(readFileSync(file));
        if (sha(kept) === archive.sha256 && kept.length === archive.bytes) return kept;
    }
    const headers = { 'user-agent': 'moto3d-asset-fetch/1.0' };
    let link = url;
    if (archive.download === 'kenney_signed_link') {
        const page = url.replace(/\/download-link\/.*$/, '/assets');
        const answer = await fetch(url, { headers: { ...headers, referer: page } });
        if (!answer.ok) throw new Error(`${url}: HTTP ${answer.status}`);
        link = String((await answer.json()).url || '');
        if (!/^https:\/\/kenney\.nl\/download\//.test(link)) throw new Error(`${url}: no signed kenney.nl link in the answer`);
    }
    const response = await fetch(link, { headers });
    if (!response.ok) throw new Error(`${link}: HTTP ${response.status}`);
    const bytes = new Uint8Array(await response.arrayBuffer());
    if (sha(bytes) !== archive.sha256 || bytes.length !== archive.bytes) throw new Error(`${archive.file}: ${sha(bytes)}, ${bytes.length} bytes; the catalogue pins ${archive.sha256}, ${archive.bytes} bytes`);
    mkdirSync(dirname(file), { recursive: true });
    writeFileSync(file, bytes);
    return bytes;
}

/**
 * @return {Promise<number>} the exit code
 */
async function main() {
    const settings = options(process.argv.slice(2));
    if (!settings.work) {
        console.error('--work=<download dir> is required');
        return 1;
    }
    const catalog = JSON.parse(readFileSync(settings.catalog, 'utf8'));
    const archives = new Map();
    let failed = 0;
    for (const record of catalog.assets) {
        const archive = record.source && record.source.archive;
        if (!archive || !record.id.startsWith(settings.only)) continue;
        const line = (status, detail = '') => console.log(`${status.padEnd(9)} ${record.id} ${record.path}${detail ? ` — ${detail}` : ''}`);
        try {
            if (!archives.has(archive.sha256)) archives.set(archive.sha256, archiveOf(archive, record.source.file_url, join(settings.work, archive.sha256.slice(7, 23), archive.file)));
            const zip = await archives.get(archive.sha256);
            const file = member(zip, archive.member);
            const licence = member(zip, archive.license_member);
            if (sha(file) !== record.sha256 || file.length !== record.bytes) throw new Error(`member ${archive.member} is ${sha(file)}, the record pins ${record.sha256}`);
            if (textSha(licence) !== record.license.sha256) throw new Error(`licence member ${archive.license_member} is ${textSha(licence)}, the record pins ${record.license.sha256}`);
            const target = join(settings.root, ...record.path.split('/'));
            const licenceTarget = join(settings.root, ...record.license.file.split('/'));
            if (settings.write) {
                mkdirSync(dirname(target), { recursive: true });
                writeFileSync(target, file);
                writeFileSync(licenceTarget, licence);
                line('written');
                continue;
            }
            const onDisk = existsSync(target) ? new Uint8Array(readFileSync(target)) : null;
            const licenceOnDisk = existsSync(licenceTarget) ? new Uint8Array(readFileSync(licenceTarget)) : null;
            if (!onDisk || sha(onDisk) !== record.sha256) { failed++; line('differs', onDisk ? `on disk ${sha(onDisk)}` : 'missing on disk'); continue; }
            if (!licenceOnDisk || textSha(licenceOnDisk) !== record.license.sha256) { failed++; line('differs', 'licence file'); continue; }
            line('same');
        } catch (error) {
            failed++;
            line('failed', error.message);
        }
    }
    return failed === 0 ? 0 : 1;
}

process.exitCode = await main();
