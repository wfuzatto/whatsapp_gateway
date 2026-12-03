#!/usr/bin/env python3
"""Local Graph API fixture used only by the mobile HTTP integration test."""
import json
import re
import sys
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import parse_qs, urlsplit

PORT = int(sys.argv[1])
LOG_PATH = sys.argv[2]
MEDIA_LOOKUPS = {}
MEDIA_BYTES = b"qa-media-download-content"


class Handler(BaseHTTPRequestHandler):
    def log_message(self, _format, *_args):
        pass

    def _write(self, status, body):
        encoded = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(encoded)))
        self.end_headers()
        self.wfile.write(encoded)

    def _write_bytes(self, status, content_type, body):
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _record(self, item):
        with open(LOG_PATH, "a", encoding="utf-8") as output:
            output.write(json.dumps(item, sort_keys=True) + "\n")

    def do_GET(self):
        parsed = urlsplit(self.path)
        has_server_token = self.headers.get("Authorization") == "Bearer private-meta-ci-token"
        template_lookup = re.fullmatch(r"/v[0-9]+\.[0-9]+/[0-9]+/message_templates", parsed.path)
        if template_lookup:
            self._record({
                "kind": "template_lookup",
                "name": parse_qs(parsed.query).get("name", [""])[0],
                "server_token": has_server_token,
            })
            return self._write(200, {"data": [{
                "name": "mobile_ci_template",
                "language": "en_US",
                "status": "APPROVED",
                "components": [{"type": "BODY", "text": "Approved test template"}],
            }]})

        media_lookup = re.fullmatch(r"/v[0-9]+\.[0-9]+/([0-9]+)", parsed.path)
        if media_lookup:
            media_id = media_lookup.group(1)
            MEDIA_LOOKUPS[media_id] = MEDIA_LOOKUPS.get(media_id, 0) + 1
            attempt = MEDIA_LOOKUPS[media_id]
            self._record({
                "kind": "media_url",
                "media_id": media_id,
                "phone_number_id": parse_qs(parsed.query).get("phone_number_id", [""])[0],
                "server_token": has_server_token,
            })
            if media_id not in {"777000001", "777000002"}:
                return self._write(404, {"error": {"message": "unknown media id"}})
            location = "expired" if media_id == "777000002" or attempt == 1 else "fresh"
            return self._write(200, {
                "url": f"https://lookaside.fbsbx.com/download/{location}/{media_id}?signature=fixture-{attempt}",
                "mime_type": "image/png",
                "file_size": len(MEDIA_BYTES),
            })

        download = re.fullmatch(r"/download/(expired|fresh)/([0-9]+)", parsed.path)
        if download:
            location, media_id = download.groups()
            status = 404 if location == "expired" else 200
            self._record({
                "kind": "media_download",
                "media_id": media_id,
                "location": location,
                "status": status,
                "server_token": has_server_token,
            })
            if status == 404:
                return self._write_bytes(404, "text/plain", b"expired")
            return self._write_bytes(200, "image/png", MEDIA_BYTES)
        return self._write(404, {"error": "not found"})

    def do_POST(self):
        length = int(self.headers.get("Content-Length", "0"))
        body = self.rfile.read(length)
        has_server_token = self.headers.get("Authorization") == "Bearer private-meta-ci-token"
        if self.path.endswith("/media"):
            media_type = re.search(rb'name="type"\r\n\r\n([^\r\n]+)', body)
            self._record({
                "path": self.path,
                "kind": "upload",
                "server_token": has_server_token,
                "messaging_product": b'name="messaging_product"' in body and b"whatsapp" in body,
                "media_type": media_type.group(1).decode() if media_type else None,
                "file": b'name="file"' in body,
            })
            return self._write(200, {"id": "9088177000000001"})
        if self.path.endswith("/messages"):
            try:
                payload = json.loads(body)
            except Exception:
                payload = {}
            self._record({
                "path": self.path,
                "kind": "send",
                "server_token": has_server_token,
                "payload": payload,
            })
            media_type = payload.get("type", "unknown")
            return self._write(200, {"messages": [{"id": f"wamid.mock.mobile.media.{media_type}.123456789"}]})
        return self._write(404, {"error": "not found"})


HTTPServer(("127.0.0.1", PORT), Handler).serve_forever()
