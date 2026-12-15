"""Ed25519 signing, exact transport inputs, and persistent domain identity."""

from __future__ import annotations

import base64
import re

from cryptography.exceptions import InvalidSignature
from cryptography.hazmat.primitives import serialization
from cryptography.hazmat.primitives.asymmetric.ed25519 import Ed25519PrivateKey, Ed25519PublicKey

from .protocol import Clock, ProtocolError, timestamp
from .store import Store, section


def b64encode(raw: bytes) -> str:
    return base64.urlsafe_b64encode(raw).decode("ascii").rstrip("=")


def b64decode(value: str, length: int | None = None) -> bytes:
    try:
        if not re.fullmatch(r"[A-Za-z0-9_-]+", value):
            raise ValueError()
        raw = base64.b64decode(value + "=" * (-len(value) % 4), altchars=b"-_", validate=True)
        if b64encode(raw) != value or (length is not None and len(raw) != length):
            raise ValueError()
        return raw
    except (ValueError, TypeError) as error:
        raise ProtocolError(401, "invalid_signature") from error


def load_secret(encoded: str) -> Ed25519PrivateKey:
    raw = b64decode(encoded)
    if len(raw) in {32, 64}:
        key = Ed25519PrivateKey.from_private_bytes(raw[:32])
        if len(raw) == 64 and key.public_key().public_bytes_raw() != raw[32:]:
            raise ValueError("The Sodium secret key contains inconsistent public-key material.")
        return key
    key = serialization.load_der_private_key(raw, password=None)
    if not isinstance(key, Ed25519PrivateKey):
        raise ValueError("ONCF_SECRET_KEY must contain an Ed25519 key.")
    return key


def sign(value: str, key: Ed25519PrivateKey) -> str:
    return b64encode(key.sign(value.encode("utf-8")))


def verify(value: str, signature: str, public_key: str) -> bool:
    try:
        Ed25519PublicKey.from_public_bytes(b64decode(public_key, 32)).verify(
            b64decode(signature, 64), value.encode("utf-8")
        )
        return True
    except (InvalidSignature, ValueError, ProtocolError):
        return False


def request_input(version, method, path, sender, receiver, key, time, nonce, body_hash, request_id):
    return "\n".join(
        (
            "ONCF-SIGNATURE-V1",
            version,
            method.upper(),
            path,
            sender,
            receiver,
            key,
            time,
            nonce,
            body_hash,
            request_id,
        )
    )


def response_input(
    version, status, method, path, sender, receiver, key, time, request_id, body_hash
):
    return "\n".join(
        (
            "ONCF-RESPONSE-V1",
            version,
            str(status),
            method.upper(),
            path,
            sender,
            receiver,
            key,
            time,
            request_id,
            body_hash,
        )
    )


def fresh(value: str, clock: Clock) -> None:
    try:
        received, _ = timestamp(value, seconds=True)
    except ProtocolError as error:
        raise ProtocolError(401, "invalid_signature") from error
    if received < clock.now() - 300 or received > clock.now() + 60:
        raise ProtocolError(401, "invalid_signature")


class Identity:
    def __init__(self, config, store: Store, clock: Clock):
        config.validate()

        def initialize(state):
            identity = section(state, "identity")
            if identity.get("domain", config.domain) != config.domain:
                raise ValueError("An existing database cannot be reused for a different domain.")
            identity["domain"] = config.domain
            if config.secret_key:
                key = load_secret(config.secret_key)
                public = b64encode(key.public_key().public_bytes_raw())
                if public != config.public_key:
                    raise ValueError(
                        "ONCF_SECRET_KEY and ONCF_PUBLIC_KEY must be a matching key pair."
                    )
                return key, public, clock.timestamp()
            if "secret" not in identity:
                key = Ed25519PrivateKey.generate()
                identity.update(
                    secret=b64encode(key.private_bytes_raw()),
                    public=b64encode(key.public_key().public_bytes_raw()),
                    created_at=clock.timestamp(),
                )
            return load_secret(identity["secret"]), identity["public"], identity["created_at"]

        self.secret, self.public, self.created_at = store.transaction(initialize)
