#!/usr/bin/env python3
"""AI feedback generator using the Emergent LLM key (Anthropic Claude).
Reads a JSON payload from stdin: {"prompt": "...", "system": "..."} and
prints the generated text to stdout. Invoked by the PHP app via shell.
"""
import sys, os, json, asyncio

def _fail(msg: str):
    sys.stderr.write(str(msg) + "\n")
    sys.exit(1)

async def _run(prompt: str, system: str) -> str:
    from emergentintegrations.llm.chat import LlmChat, UserMessage
    key = os.environ.get("EMERGENT_LLM_KEY", "")
    if not key:
        _fail("EMERGENT_LLM_KEY not set")
    chat = LlmChat(
        api_key=key,
        session_id="farepay-feedback-" + os.urandom(4).hex(),
        system_message=system,
    ).with_model("anthropic", "claude-sonnet-4-6")
    resp = await chat.send_message(UserMessage(text=prompt))
    if isinstance(resp, str):
        return resp
    return getattr(resp, "text", None) or getattr(resp, "content", None) or str(resp)

def main():
    raw = sys.stdin.read()
    try:
        data = json.loads(raw) if raw.strip() else {}
    except Exception:
        data = {"prompt": raw}
    prompt = data.get("prompt", "")
    system = data.get("system", "You are a helpful assistant.")
    if not prompt:
        _fail("empty prompt")
    try:
        text = asyncio.run(_run(prompt, system))
    except Exception as e:
        _fail("AI error: " + str(e))
    sys.stdout.write(text.strip())

if __name__ == "__main__":
    main()
