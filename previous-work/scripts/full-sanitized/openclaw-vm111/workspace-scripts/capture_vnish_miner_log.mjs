#!/usr/bin/env node

const [url, durationText = "4000"] = process.argv.slice(2);

if (!url) {
  console.error("usage: capture_vnish_miner_log.mjs ws://HOST/api/v1/logs-ws/miner [duration-ms]");
  process.exit(2);
}

const durationMs = Number.parseInt(durationText, 10);
if (!Number.isFinite(durationMs) || durationMs < 250 || durationMs > 30000) {
  console.error("duration-ms must be between 250 and 30000");
  process.exit(2);
}

let opened = false;
let finished = false;
const socket = new WebSocket(url);

function finish(code) {
  if (finished) return;
  finished = true;
  try {
    socket.close();
  } catch {
    // The socket may already be closed.
  }
  process.exitCode = code;
}

socket.addEventListener("open", () => {
  opened = true;
  setTimeout(() => finish(0), durationMs);
});

socket.addEventListener("message", async (event) => {
  if (typeof event.data === "string") {
    process.stdout.write(event.data);
    if (!event.data.endsWith("\n")) process.stdout.write("\n");
    return;
  }
  if (event.data instanceof Blob) {
    const text = await event.data.text();
    process.stdout.write(text);
    if (!text.endsWith("\n")) process.stdout.write("\n");
    return;
  }
  process.stdout.write(Buffer.from(event.data).toString("utf8"));
});

socket.addEventListener("error", () => {
  if (!opened) finish(1);
});

socket.addEventListener("close", () => {
  if (!finished) finish(opened ? 0 : 1);
});

setTimeout(() => finish(opened ? 0 : 1), durationMs + 5000);
