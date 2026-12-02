/**
 * Stages the npm files package.json declares under civikitchen.vendor into
 * dist/vendor/<package>/, the copy a release archive serves without node_modules/.
 * The build script runs it after the install: `bun .civikitchen/vendor-assets.ts`.
 */

import {
  copyFileSync,
  existsSync,
  mkdirSync,
  readdirSync,
  readFileSync,
  rmSync,
  statSync,
  writeFileSync,
} from "node:fs";
import { dirname, join } from "node:path";

const root = join(import.meta.dirname, "..");
const VENDOR_DIR = "dist/vendor";
const EXACT_VERSION = /^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?$/;
const SAFE_FILE = /^(?!\/)(?!.*(^|\/)\.\.?(\/|$))[A-Za-z0-9._@+/-]+$/;
const LICENSE_FILE = /^(licen[cs]e|copying)(\.(md|txt))?$/i;

interface Manifest {
  name: string;
  version: string;
  license: string;
  dependencies: string[];
}

function fail(message: string): never {
  console.error(`vendor-assets: ${message}`);
  process.exit(1);
}

function record(value: unknown): Record<string, unknown> {
  return typeof value === "object" && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : {};
}

function manifest(dir: string): Manifest {
  const file = join(dir, "package.json");
  if (!existsSync(file)) {
    fail(`${file} is missing; run bun install --frozen-lockfile`);
  }
  const parsed = record(JSON.parse(readFileSync(file, "utf8")));
  return {
    name: String(parsed.name),
    version: String(parsed.version),
    license: typeof parsed.license === "string" ? parsed.license : "unknown",
    dependencies: Object.keys(record(parsed.dependencies)),
  };
}

/** The nearest node_modules/<name> from a package up to the repository root, as Node resolves it. */
function resolvePackage(from: string, name: string): string {
  for (let dir = from; ; dir = dirname(dir)) {
    const candidate = join(dir, "node_modules", name);
    if (existsSync(join(candidate, "package.json"))) {
      return candidate;
    }
    if (dir === root || dirname(dir) === dir) {
      fail(`${name}, a dependency of ${from}, is not installed; run bun install --frozen-lockfile`);
    }
  }
}

/** The runtime dependency tree below a package, each installed package once, resolved as Node does. */
function dependencyTree(dir: string): [string, Manifest][] {
  const found = new Map<string, Manifest>();
  const queue = [dir];
  for (let current = queue.shift(); current !== undefined; current = queue.shift()) {
    for (const name of manifest(current).dependencies) {
      const located = resolvePackage(current, name);
      if (!found.has(located)) {
        found.set(located, manifest(located));
        queue.push(located);
      }
    }
  }
  return [...found].sort(
    ([, left], [, right]) =>
      left.name.localeCompare(right.name) || left.version.localeCompare(right.version),
  );
}

function licenseFile(dir: string): string | undefined {
  const name = readdirSync(dir).find((entry) => LICENSE_FILE.test(entry));
  return name === undefined ? undefined : join(dir, name);
}

function section(title: string, text: string): string {
  const rule = "=".repeat(72);
  return `${rule}\n${title}\n${rule}\n\n${text.trimEnd()}\n`;
}

function thirdPartyLicenses(source: string, own: Manifest): string {
  const sections = dependencyTree(source).map(([dir, dependency]) => {
    const file = licenseFile(dir);
    if (file === undefined) {
      console.error(
        `vendor-assets: note: ${dependency.name} ${dependency.version} ships no license file; recorded by its license field`,
      );
    }
    const text =
      file === undefined
        ? `The package ships no license text; its package.json declares: ${dependency.license}`
        : readFileSync(file, "utf8");
    return section(`${dependency.name} ${dependency.version} (${dependency.license})`, text);
  });
  const body =
    sections.length === 0
      ? "None: the package declares no runtime dependencies.\n"
      : sections.join("\n");
  return `Runtime dependencies of ${own.name} ${own.version}, which its files may bundle.\n\n${body}`;
}

const own = record(JSON.parse(readFileSync(join(root, "package.json"), "utf8")));
const pins = record(own.dependencies);
const vendor = record(record(own.civikitchen).vendor);
if (Object.keys(vendor).length === 0) {
  fail("package.json declares no civikitchen.vendor packages");
}
interface Staging {
  name: string;
  pin: string;
  source: string;
  files: string[];
  license: string;
  thirdParty: string;
}

// Every package is checked and its licenses collected before anything is written.
const staging: Staging[] = Object.entries(vendor).map(([name, files]) => {
  if (
    !Array.isArray(files) ||
    files.length === 0 ||
    files.some((file) => typeof file !== "string" || !SAFE_FILE.test(file))
  ) {
    fail(
      `civikitchen.vendor.${name} must list files relative to the package; ckconform names the problem`,
    );
  }
  const pin = pins[name];
  if (typeof pin !== "string" || !EXACT_VERSION.test(pin)) {
    fail(`${name} needs an exact version in package.json dependencies`);
  }
  const source = join(root, "node_modules", name);
  const installed = manifest(source);
  if (installed.version !== pin) {
    fail(
      `node_modules holds ${name} ${installed.version}, package.json pins ${pin}; run bun install --frozen-lockfile`,
    );
  }
  const license = licenseFile(source);
  if (license === undefined) {
    fail(`${name} ${pin} ships no license file to stage`);
  }
  const missing = (files as string[]).find(
    (file) => !existsSync(join(source, file)) || !statSync(join(source, file)).isFile(),
  );
  if (missing !== undefined) {
    fail(`${name} ${pin} has no file ${missing}`);
  }
  return {
    name,
    pin,
    source,
    files: files as string[],
    license,
    thirdParty: thirdPartyLicenses(source, installed),
  };
});

for (const { name, pin, source, files, license, thirdParty } of staging) {
  const target = join(root, VENDOR_DIR, name);
  rmSync(target, { recursive: true, force: true });
  for (const file of files) {
    mkdirSync(dirname(join(target, file)), { recursive: true });
    copyFileSync(join(source, file), join(target, file));
  }
  copyFileSync(license, join(target, "LICENSE"));
  writeFileSync(join(target, "THIRD-PARTY-LICENSES"), thirdParty);
  console.log(`vendor-assets: staged ${name} ${pin} in ${VENDOR_DIR}/${name}`);
}
