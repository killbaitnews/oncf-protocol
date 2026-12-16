import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import test from "node:test";
import { earlier, ProtocolError, timestamp } from "../src/protocol.js";

const whole = "2026-12-16T12:00:00";

test("Timestamp normalization preserves arbitrary fractional precision", () => {
  const seconds = Date.parse(whole + "Z") / 1000;
  assert.deepEqual(timestamp(whole + "Z"), [seconds, ""]);
  for (const [fraction, expected] of [
    ["0", ""],
    ["000000", ""],
    ["1", "1"],
    ["1200", "12"],
    ["00001000", "00001"],
    ["12345678901234567890123000", "12345678901234567890123"],
    ["99999999999999999999999999", "99999999999999999999999999"],
  ]) {
    assert.deepEqual(timestamp(whole + "." + fraction + "Z"), [
      seconds,
      expected,
    ]);
  }
});

test("Timestamp ordering and seconds-only validation retain protocol semantics", () => {
  assert.equal(earlier(whole + "Z", whole + ".00000Z"), false);
  assert.equal(earlier(whole + ".100Z", whole + ".1Z"), false);
  assert.equal(
    earlier(whole + ".000000000000000001Z", whole + ".000000000000000002Z"),
    true,
  );
  assert.equal(earlier(whole + ".999Z", "2026-12-16T12:00:01Z"), true);
  assert.deepEqual(timestamp(whole + "Z", true), timestamp(whole + "Z"));
  for (const value of [
    whole + ".Z",
    whole + ".1xZ",
    whole + ".123+00:00",
    "2026-02-30T12:00:00Z",
  ]) {
    assert.throws(() => timestamp(value), ProtocolError);
  }
  for (const fraction of ["0", "000", "123456789"]) {
    assert.throws(
      () => timestamp(whole + "." + fraction + "Z", true),
      ProtocolError,
    );
  }
});

test("Adversarial fractional seconds finish within a bounded subprocess", () => {
  // A subprocess timeout catches the original quadratic replacement without
  // allowing a regression to block the test runner's event loop indefinitely.
  const moduleUrl = new URL("../src/protocol.js", import.meta.url).href;
  const output = execFileSync(
    process.execPath,
    [
      "--input-type=module",
      "-e",
      `
        import assert from "node:assert/strict";
        const { timestamp, earlier, ProtocolError } = await import(${JSON.stringify(moduleUrl)});
        const base = ${JSON.stringify(whole)};
        const zeros = "0".repeat(1_000_000);
        const fraction = zeros + "1";
        assert.equal(timestamp(base + "." + fraction + "Z")[1], fraction);
        assert.equal(timestamp(base + "." + fraction + "000000Z")[1], fraction);
        assert.equal(timestamp(base + ".1" + zeros + "Z")[1], "1");
        assert.equal(timestamp(base + "." + zeros + "Z")[1], "");
        assert.equal(earlier(base + "." + fraction + "Z", base + "." + zeros + "2Z"), true);
        assert.throws(() => timestamp(base + "." + fraction + "xZ"), ProtocolError);
        process.stdout.write("bounded timestamp processing passed");
      `,
    ],
    { timeout: 10_000, encoding: "utf8", stdio: ["ignore", "pipe", "pipe"] },
  );
  assert.equal(output, "bounded timestamp processing passed");
});
