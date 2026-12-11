"""Disposable loopback SMTP test server; first DATA is rejected with 451."""
import pathlib
import socketserver
import sys
import threading


class Handler(socketserver.StreamRequestHandler):
    def reply(self, line):
        self.wfile.write(line + b"\r\n")
        self.wfile.flush()

    def handle(self):
        self.request.settimeout(10)
        self.reply(b"220 localhost Novora synthetic SMTP fixture")
        while True:
            line = self.rfile.readline(65537)
            if not line or len(line) > 65536:
                return
            command = line.strip().split(b" ", 1)[0].upper()
            if command in (b"EHLO", b"HELO"):
                self.reply(b"250 localhost")
            elif command in (b"MAIL", b"RCPT", b"RSET", b"NOOP"):
                self.reply(b"250 OK")
            elif command == b"QUIT":
                self.reply(b"221 Bye")
                return
            elif command == b"DATA":
                self.reply(b"354 End data with <CRLF>.<CRLF>")
                message = bytearray()
                while True:
                    data = self.rfile.readline(65537)
                    if data in (b".\r\n", b".\n"):
                        break
                    if not data or len(message) + len(data) > 65536:
                        return
                    message.extend(data[1:] if data.startswith(b"..") else data)
                with self.server.attempt_lock:
                    self.server.attempts += 1
                    attempt = self.server.attempts
                    (self.server.capture / f"attempt-{attempt}.eml").write_bytes(message)
                self.reply(b"451 Temporary local failure" if attempt == 1 else b"250 Accepted")
            else:
                self.reply(b"500 Unsupported fixture command")


if __name__ == "__main__":
    capture = pathlib.Path(sys.argv[1])
    with socketserver.ThreadingTCPServer(("127.0.0.1", 0), Handler) as server:
        server.daemon_threads = True
        server.capture = capture
        server.attempts = 0
        server.attempt_lock = threading.Lock()
        (capture / "port").write_text(str(server.server_address[1]), encoding="ascii")
        server.serve_forever()
