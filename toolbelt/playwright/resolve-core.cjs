// The browser image must match the CLI that runs the suite. An isolated
// Bun install can put that CLI and its playwright-core in a workspace.
const fs = require("node:fs");
const path = require("node:path");
const { createRequire } = require("node:module");

const versions = new Map();

function inspect(directory) {
  const cli = path.join(directory, "node_modules/.bin/playwright");
  if (fs.existsSync(cli)) {
    const playwright = createRequire(fs.realpathSync(cli)).resolve("playwright/package.json");
    const core = createRequire(playwright).resolve("playwright-core/package.json");
    versions.set(JSON.parse(fs.readFileSync(core, "utf8")).version, core);
  }
  // The staged context contains only the root and workspace manifests.
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    if (entry.isDirectory() && entry.name !== "node_modules") {
      inspect(path.join(directory, entry.name));
    }
  }
}

inspect(process.cwd());
if (versions.size > 1) {
  throw new Error(`The workspace uses multiple Playwright versions: ${[...versions.keys()].join(", ")}`);
}
const manifest = versions.values().next().value ?? "node_modules/playwright-core/package.json";
process.stdout.write(fs.readFileSync(manifest));
