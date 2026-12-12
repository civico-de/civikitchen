// Pass this function directly to page.evaluate on a synthetic test page.
// Only the selected field names and types leave the browser.
export function crmSettings({ vars = [], modules = [] }) {
  function shape(value) {
    if (value === null) return "null";
    if (["string", "number", "boolean"].includes(typeof value)) return typeof value;
    if (Array.isArray(value)) {
      const types = [...new Set(value.map(shape))].sort();
      return `Array<${types.join(" | ") || "unknown"}>`;
    }
    if (typeof value !== "object" || Object.getPrototypeOf(value) !== Object.prototype) {
      throw new Error("Expected JSON settings");
    }
    const fields = Object.keys(value)
      .sort()
      .map((key) => {
        if (!/^[a-zA-Z_$][a-zA-Z0-9_$-]*$/.test(key)) {
          throw new Error("Capture static field names only, never data keyed by record or label");
        }
        return `${JSON.stringify(key)}: ${shape(value[key])}`;
      });
    return `{ ${fields.join("; ")} }`;
  }

  function select(source, names) {
    return Object.fromEntries(
      names.map((name) => {
        if (!source || !Object.hasOwn(source, name)) {
          throw new Error(`Missing CRM setting: ${name}`);
        }
        return [name, source[name]];
      }),
    );
  }

  if (
    ![vars, modules].every(
      (list) => Array.isArray(list) && list.every((key) => typeof key === "string"),
    )
  ) {
    throw new Error("Expected arrays of namespace and module names");
  }
  if (!vars.length && !modules.length)
    throw new Error("Choose CRM.vars namespaces or Angular modules");
  if (modules.includes("vars")) throw new Error("Select CRM.vars namespaces separately");
  const lines = [];
  if (modules.length)
    lines.push(`interface CiviKitchenCRMSettings ${shape(select(window.CRM, modules))}`);
  if (vars.length)
    lines.push(`interface CiviKitchenCRMVars ${shape(select(window.CRM?.vars, vars))}`);
  return lines
    .map(
      (line) =>
        `// Generated declaration compared byte for byte in Playwright.\n// prettier-ignore\n${line}\n`,
    )
    .join("");
}
