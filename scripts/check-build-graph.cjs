const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');

const publicRoot = path.resolve(__dirname, '../backend/public');
const buildRoot = path.join(publicRoot, 'build');
const manifestPath = path.join(buildRoot, 'manifest.json');
const manifestBytes = fs.readFileSync(manifestPath);
const manifest = JSON.parse(manifestBytes);
const artifacts = new Map();
const stylesheets = new Set();
const hash = (bytes) => crypto.createHash('sha256').update(bytes).digest('hex');

function inspect(file) {
    const resolved = fs.realpathSync(file);
    if (!resolved.startsWith(publicRoot + path.sep) || !fs.statSync(resolved).isFile()) {
        throw new Error('Build graph escaped the public artifact root.');
    }
    const name = path.relative(publicRoot, resolved).split(path.sep).join('/');
    if (!artifacts.has(name)) {
        const bytes = fs.readFileSync(resolved);
        artifacts.set(name, { path: name, bytes: bytes.length, sha256: hash(bytes) });
    }
    return resolved;
}

for (const entry of Object.values(manifest)) {
    for (const reference of [entry.file, ...(entry.css || []), ...(entry.assets || [])]) {
        if (typeof reference !== 'string' || path.isAbsolute(reference) || reference.split('/').includes('..')) {
            throw new Error('Invalid manifest artifact reference.');
        }
        const file = inspect(path.join(buildRoot, reference));
        if (file.endsWith('.css')) stylesheets.add(file);
    }
    for (const key of [...(entry.imports || []), ...(entry.dynamicImports || [])]) {
        if (!Object.hasOwn(manifest, key)) throw new Error('Manifest import has no matching entry.');
    }
}

let localCssUrls = 0;
for (const file of stylesheets) {
    for (const match of fs.readFileSync(file, 'utf8').matchAll(/url\(([^)]+)\)/g)) {
        const url = match[1].trim().replace(/^(['"])(.*)\1$/, '$2');
        if (/^(?:data:|https?:|#)/i.test(url)) continue;
        const decoded = decodeURIComponent(url.split(/[?#]/)[0]);
        inspect(decoded.startsWith('/') ? path.join(publicRoot, decoded.slice(1)) : path.resolve(path.dirname(file), decoded));
        localCssUrls += 1;
    }
}

console.log(JSON.stringify({
    format: 'phangan-build-graph-v1',
    manifest_sha256: hash(manifestBytes),
    manifest_entries: Object.keys(manifest).length,
    css_files: stylesheets.size,
    local_css_urls: localCssUrls,
    artifacts: [...artifacts.values()].sort((left, right) => left.path.localeCompare(right.path)),
}, null, 2));
