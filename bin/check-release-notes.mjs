// Exercise the configured preset and writer without creating tags or publishing.
import { readFileSync } from 'node:fs';
import assert from 'node:assert/strict';
import { generateNotes } from '@semantic-release/release-notes-generator';

const { plugins } = JSON.parse(readFileSync('.releaserc.json', 'utf8'));
const [, options] = plugins.find(([name]) => name === '@semantic-release/release-notes-generator');
const notes = await generateNotes(options, {
  cwd: process.cwd(),
  options: { repositoryUrl: 'https://github.com/kalle-works/euromail-wordpress.git' },
  commits: [{ hash: '0123456789abcdef', message: 'fix: preserve delivery events' }],
  lastRelease: { version: '1.0.0', gitTag: 'v1.0.0' },
  nextRelease: { version: '1.0.1', gitTag: 'v1.0.1' },
  logger: { log() {} },
});
assert.match(notes, /preserve delivery events/);
console.log('Release notes rendered successfully.');
