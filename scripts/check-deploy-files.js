'use strict';

const { spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');

function git(args, options = {}) {
  return spawnSync('git', args, {
    cwd: options.cwd,
    encoding: options.encoding,
    maxBuffer: 64 * 1024 * 1024,
  });
}

const repoResult = git(['rev-parse', '--show-toplevel'], { cwd: __dirname, encoding: 'utf8' });
if (repoResult.error || repoResult.status !== 0) {
  console.error('ERROR: run this check from a Git repository.');
  process.exit(2);
}

const repoRoot = repoResult.stdout.trim();
const inputPaths = process.argv.slice(2);
if (inputPaths.length === 0) {
  console.error('Usage: check-deploy-files.bat <path> [<path> ...]');
  process.exit(2);
}

// Refresh the remote-tracking ref so a stale local origin/main cannot approve a deploy.
const fetchResult = git(['fetch', '--quiet', 'origin', '+main:refs/remotes/origin/main'], { cwd: repoRoot, encoding: 'utf8' });
if (fetchResult.error || fetchResult.status !== 0) {
  console.error('ERROR: could not refresh origin/main; no files were approved.');
  const details = (fetchResult.stderr || '').trim();
  if (details) console.error(details);
  process.exit(2);
}

function normalizePath(input) {
  if (!input || /^[A-Za-z]:/.test(input)) return null;
  const slashPath = input.replace(/\\/g, '/').replace(/^\.\//, '');
  if (slashPath.startsWith('/') || slashPath.split('/').includes('..')) return null;
  const absolutePath = path.resolve(repoRoot, ...slashPath.split('/'));
  const relativeToRoot = path.relative(repoRoot, absolutePath);
  if (relativeToRoot === '..' || relativeToRoot.startsWith(`..${path.sep}`) || path.isAbsolute(relativeToRoot)) return null;
  return { slashPath, absolutePath };
}

const approved = [];
const refused = [];

for (const input of inputPaths) {
  const entry = normalizePath(input);
  if (!entry || entry.slashPath === '') {
    refused.push(`${input} (path must be relative to the repository)`);
    continue;
  }

  let workingBytes;
  try {
    workingBytes = fs.readFileSync(entry.absolutePath);
  } catch (error) {
    refused.push(`${entry.slashPath} (cannot read working-tree file)`);
    continue;
  }

  const mainResult = git(['show', `origin/main:${entry.slashPath}`], { cwd: repoRoot });
  if (mainResult.error || mainResult.status !== 0) {
    refused.push(`${entry.slashPath} (not present in origin/main)`);
    continue;
  }

  if (workingBytes.equals(mainResult.stdout)) {
    approved.push(entry.slashPath);
  } else {
    refused.push(`${entry.slashPath} (does not match origin/main)`);
  }
}

console.log('Approved for upload (origin/main):');
console.log(approved.length ? approved.map((name) => `  ${name}`).join('\n') : '  <none>');

if (refused.length) {
  console.log('Refused:');
  for (const item of refused) console.log(`  ${item}`);
  process.exit(1);
}
