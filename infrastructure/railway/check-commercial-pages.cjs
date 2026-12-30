// A missing directory in the Docker context can silently empty a Vite glob.
const { existsSync } = require('node:fs');
const manifest = require('../../public/build/manifest.json');

for (const page of [
    'Agents/Discover', 'Agents/Consultations', 'Commercial/Services',
    'Commercial/Service', 'Commercial/Agents', 'Commercial/Consultation',
]) {
    const entry = manifest['resources/js/Pages/' + page + '.jsx'];
    if (!entry?.file || !existsSync(__dirname + '/../../public/build/' + entry.file)) {
        throw new Error('Missing production page bundle for ' + page);
    }
}
