import { copyFile, cp } from "node:fs/promises";

const dist = new URL("./dist/", import.meta.url);
await cp(new URL("./public/", import.meta.url), dist, { recursive: true });
await copyFile(new URL("../TEST_VECTORS.json", import.meta.url), new URL("TEST_VECTORS.json", dist));
