"""Loopback SMTP sink: never relays messages or loads application credentials."""
import base64
import email
import email.policy
import os
from pathlib import Path
import socketserver
import subprocess
import threading


class Sink(socketserver.StreamRequestHandler):
    messages = []
    connections = 0
    authentications = 0
    rejected = 0

    def handle(self):
        self.request.settimeout(10)
        Sink.connections += 1
        recipients = []
        sender = ''
        login = 0

        def reply(value):
            self.wfile.write((value + '\r\n').encode('ascii'))
            self.wfile.flush()

        reply('220 localhost SendMails fixture')
        while raw := self.rfile.readline():
            command = raw.decode('ascii').strip()
            upper = command.upper()
            if login:
                expected = 'fixture' if login == 1 else 'fixture-only'
                assert base64.b64decode(command).decode() == expected
                if login == 1:
                    login = 2
                    reply('334 UGFzc3dvcmQ6')
                else:
                    login = 0
                    Sink.authentications += 1
                    reply('235 Authentication successful')
            elif upper.startswith('EHLO'):
                reply('250-localhost\r\n250-AUTH LOGIN\r\n250 SIZE 10485760')
            elif upper == 'AUTH LOGIN':
                login = 1
                reply('334 VXNlcm5hbWU6')
            elif upper.startswith('MAIL FROM:'):
                sender = command[len('MAIL FROM:'):].strip()
                recipients = []
                reply('250 Sender OK')
            elif upper.startswith('RCPT TO:'):
                address = command[len('RCPT TO:'):].strip()
                if 'reject@example.invalid' in address:
                    Sink.rejected += 1
                    reply('550 Recipient rejected by fixture')
                else:
                    recipients.append(address)
                    reply('250 Recipient OK')
            elif upper == 'DATA':
                reply('354 End with a dot')
                content = bytearray()
                while line := self.rfile.readline():
                    if line == b'.\r\n':
                        break
                    content.extend(line[1:] if line.startswith(b'..') else line)
                Sink.messages.append((sender, recipients.copy(), bytes(content)))
                reply('250 Message accepted locally')
            elif upper == 'QUIT':
                reply('221 Goodbye')
                break
            elif upper in ('RSET', 'NOOP'):
                recipients = []
                reply('250 OK')
            else:
                raise AssertionError('Unexpected SMTP command: ' + upper.split(' ')[0])


if __name__ == '__main__':
    with socketserver.ThreadingTCPServer(('127.0.0.1', 0), Sink) as server:
        server.daemon_threads = True
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        env = dict(os.environ, SENDMAILS_LOCAL_SMTP_PORT=str(server.server_address[1]))
        try:
            result = subprocess.run(['php', str(Path(__file__).with_name('smtp_transport_fixture.php'))],
                                    env=env, capture_output=True, text=True, timeout=30)
            assert result.returncode == 0, result.stdout + result.stderr
            assert len(Sink.messages) == 3, len(Sink.messages)
            assert Sink.connections == 2, Sink.connections
            assert Sink.authentications == 2, Sink.authentications
            assert Sink.rejected == 1, Sink.rejected
            messages = [email.message_from_bytes(raw, policy=email.policy.default) for _, _, raw in Sink.messages]
            assert str(messages[0]['Subject']) == 'Prueba áéíóú'
            assert 'José' in str(messages[0]['To'])
            assert set(Sink.messages[0][1]) == {'<first@example.invalid>', '<hidden@example.invalid>'}
            assert Sink.messages[1][1] == ['<second@example.invalid>']
            assert messages[0]['Reply-To'] and messages[0]['List-Unsubscribe']
            assert messages[1]['Reply-To'] is None and messages[1]['List-Unsubscribe'] is None
            assert messages[0]['Bcc'] is None
            assert any(part.get_content_disposition() == 'inline' for part in messages[0].walk())
            assert any(part.get_filename() == 'prueba.txt' for part in messages[0].walk())
            assert not list(messages[1].iter_attachments())
            assert 'Contenido independiente' in messages[1].get_body(preferencelist=('plain',)).get_content()
            assert 'Primer mensaje' not in messages[1].get_body(preferencelist=('plain',)).get_content()
            assert Sink.messages[2][1] == ['<recovery@example.invalid>']
            print('SMTP TRANSPORT OK: autenticación, UTF-8, BCC, Reply-To, bajas, adjuntos, imagen inline, conexión reutilizada, aislamiento, rechazo sin reintento y recuperación. Solo loopback; sin red externa.')
        finally:
            server.shutdown()
            thread.join(timeout=5)
