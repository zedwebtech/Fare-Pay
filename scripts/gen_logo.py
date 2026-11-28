#!/usr/bin/env python3
"""Company logo generator using the Emergent LLM key (Gemini Nano Banana).
Reads {"prompt": "..."} from stdin and prints the generated image as a
base64 PNG string to stdout. Invoked by the PHP app via shell.
"""
import sys, os, json, asyncio, base64


def _fail(msg: str):
    sys.stderr.write(str(msg) + "\n")
    sys.exit(1)


async def _run(prompt: str) -> str:
    from emergentintegrations.llm.chat import LlmChat, UserMessage
    key = os.environ.get("EMERGENT_LLM_KEY", "")
    if not key:
        _fail("EMERGENT_LLM_KEY not set")
    chat = LlmChat(
        api_key=key,
        session_id="farepay-logo-" + os.urandom(4).hex(),
        system_message="You are a professional brand logo designer.",
    )
    chat.with_model("gemini", "gemini-3.1-flash-image-preview").with_params(
        modalities=["image", "text"]
    )
    _text, images = await chat.send_message_multimodal_response(UserMessage(text=prompt))
    if not images:
        _fail("No image returned")
    return images[0]["data"]  # base64 string


def main():
    raw = sys.stdin.read()
    try:
        data = json.loads(raw) if raw.strip() else {}
    except Exception:
        data = {}
    prompt = data.get("prompt", "")
    if not prompt:
        _fail("empty prompt")
    try:
        b64 = asyncio.run(_run(prompt))
    except Exception as e:
        _fail("Logo error: " + str(e))
    sys.stdout.write(b64.strip())


if __name__ == "__main__":
    main()
