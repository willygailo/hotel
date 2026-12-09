#!/usr/bin/env python3
"""
Marvelous Hotel — Neural Text-to-Speech Synthesizer (Tagalog & English)
Reads UTF-8 speech script from stdin and writes MP3 audio via Microsoft Edge Neural TTS.
"""

import argparse
import asyncio
import glob
import os
import sys


def ensure_user_site_packages() -> None:
    """Allow Apache/XAMPP service users (nobody/www-data) to import project or user edge_tts."""
    project_root = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", ".."))
    candidates = glob.glob(os.path.join(project_root, ".venv", "lib", "python3.*", "site-packages"))
    candidates.extend(glob.glob("/opt/tts-venv/lib/python3.*/site-packages"))
    candidates.extend([
        "/usr/local/lib/python3.14/dist-packages",
        "/home/willygailo/.local/lib/python3.14/site-packages",
    ])
    candidates.extend(glob.glob("/home/*/.local/lib/python3.*/site-packages"))
    for path in candidates:
        if os.path.isdir(path) and path not in sys.path:
            sys.path.append(path)


ensure_user_site_packages()

import edge_tts  # noqa: E402


async def synthesize(text: str, voice: str, fallback_voice: str, rate: str, output_path: str) -> str:
    voices = [voice]
    if fallback_voice and fallback_voice != voice:
        voices.append(fallback_voice)

    last_err = None
    tmp_path = f"{output_path}.part.{os.getpid()}"
    for candidate in voices:
        try:
            comm = edge_tts.Communicate(text=text, voice=candidate, rate=rate)
            await comm.save(tmp_path)
            if os.path.isfile(tmp_path) and os.path.getsize(tmp_path) > 256:
                os.replace(tmp_path, output_path)
                return candidate
        except Exception as exc:  # pragma: no cover - network/service fallback
            last_err = exc
            try:
                if os.path.exists(tmp_path):
                    os.remove(tmp_path)
            except OSError:
                pass

    raise RuntimeError(f"TTS synthesis failed: {last_err}")


def main() -> int:
    parser = argparse.ArgumentParser(description="Synthesize speech to MP3 via edge-tts")
    parser.add_argument("--voice", required=True, help="Primary Edge Neural voice ID")
    parser.add_argument("--fallback-voice", default="", help="Fallback Edge Neural voice ID")
    parser.add_argument("--rate", default="+0%", help="Speech rate adjustment")
    parser.add_argument("--output", required=True, help="Destination MP3 file path")
    args = parser.parse_args()

    text = sys.stdin.read().strip()
    if not text:
        sys.stderr.write("Empty input text\n")
        return 2

    used_voice = asyncio.run(
        synthesize(text, args.voice, args.fallback_voice, args.rate, args.output)
    )
    sys.stdout.write(used_voice)
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
