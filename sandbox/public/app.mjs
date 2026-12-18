import { verifyExchange } from "./verify.mjs";

const form = document.querySelector("#exchange-form");
const scenario = document.querySelector("#scenario");
const editor = document.querySelector("#exchange");
const clock = document.querySelector("#clock");
const status = document.querySelector("#status");
const checks = document.querySelector("#checks");
const examples = [];
let revision = 0;

function wireMessage(message) {
  const { canonical_utf8, canonical_hex, ...wire } = message;
  return wire;
}

function renderCheck(label, check) {
  const article = document.createElement("article");
  const heading = document.createElement("h3");
  heading.textContent = label;
  const summary = document.createElement("p");
  summary.className = check.valid ? "pass" : "fail";
  summary.textContent = check.valid ? "Signature and body hash verified." : check.error;
  article.append(heading, summary);

  if (check.canonical) {
    const details = document.createElement("details");
    const title = document.createElement("summary");
    title.textContent = "Canonical input and computed hash";
    const canonical = document.createElement("pre");
    canonical.textContent = check.canonical;
    const hash = document.createElement("pre");
    hash.textContent = check.bodyHash;
    details.append(title, canonical, hash);
    article.append(details);
  }
  checks.append(article);
}

async function verify() {
  const attempt = ++revision;
  checks.replaceChildren();
  status.textContent = "Verifying exchange…";
  try {
    const verificationTime = clock.value.trim();
    const time = verificationTime ? Date.parse(verificationTime) : Date.now();
    if (verificationTime && !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/.test(verificationTime)) {
      throw new Error("Enter a UTC time in YYYY-MM-DDTHH:mm:ssZ format.");
    }
    const result = await verifyExchange(JSON.parse(editor.value), time);
    if (attempt !== revision) return;
    renderCheck("Request", result.request);
    if (result.response) renderCheck("Response", result.response);
    status.textContent = Object.values(result).every((check) => check.valid)
      ? "All supplied messages verified."
      : "Verification failed.";
  } catch (error) {
    if (attempt === revision) status.textContent = error.message;
  }
}

function loadExample() {
  if (scenario.value === "") {
    clock.value = "";
    revision++;
    checks.replaceChildren();
    status.textContent = "Paste a capture and verify it.";
    editor.focus();
    return;
  }
  const { keys, request, response } = examples[Number(scenario.value)];
  editor.value = JSON.stringify({ keys, request: wireMessage(request), response: wireMessage(response) }, null, 2);
  clock.value = response.headers["ONCF-Timestamp"];
  void verify();
}

form.addEventListener("submit", (event) => {
  event.preventDefault();
  void verify();
});
scenario.addEventListener("change", loadExample);
form.addEventListener("input", (event) => {
  if (event.target === scenario) return;
  revision++;
  checks.replaceChildren();
  status.textContent = "Verify the edited exchange to refresh the result.";
});

try {
  const file = await fetch("./TEST_VECTORS.json");
  if (!file.ok) throw new Error("Test vectors unavailable");
  const vectors = await file.json();
  const samples = [
    { description: "Create a comment", request: vectors.request, response: vectors.response },
    ...vectors.federation_exchanges,
  ];
  for (const sample of samples) {
    const { request, response } = sample;
    const keys = vectors.keys.filter((key) =>
      key.domain === request.headers["ONCF-Domain"] || key.domain === response.headers["ONCF-Domain"]);
    scenario.add(new Option(sample.description, String(examples.length)));
    examples.push({ keys, request, response });
  }
  if (!editor.value && revision === 0) {
    scenario.value = "0";
    loadExample();
  }
} catch {
  if (revision === 0) status.textContent = "Examples could not be loaded. You can still paste a capture.";
}
