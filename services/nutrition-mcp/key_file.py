"""Create and load a private local Nutrition MCP key."""
import hashlib
import os
import re
import secrets
import stat


def generate_key(path):
    key = 'nutrition_mcp_' + secrets.token_urlsafe(32)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    with os.fdopen(fd, 'w', encoding='ascii') as output:
        output.write(key + '\n')
    return hashlib.sha256(key.encode('ascii')).hexdigest()


def read_key(path):
    with path.open('rb') as source:
        metadata = os.fstat(source.fileno())
        if not stat.S_ISREG(metadata.st_mode) or metadata.st_mode & 0o077:
            raise ValueError('Il file della chiave deve essere privato. Imposta i permessi a 600.')
        key = source.read(128).strip()
    if not re.fullmatch(rb'nutrition_mcp_[A-Za-z0-9_-]{43}', key):
        raise ValueError('Formato della chiave MCP non valido.')
    return key.decode('ascii')
