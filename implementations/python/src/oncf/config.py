"""Environment-based configuration; peer consent is recorded separately."""

from __future__ import annotations

import ipaddress
import os
from dataclasses import dataclass, field
from pathlib import Path

from .protocol import contacts, domain, parse_json


def default_capabilities() -> dict[str, bool]:
    names = (
        "supports_new_comments",
        "supports_deletions",
        "supports_edits",
        "supports_vote_updates",
        "supports_images",
        "supports_videos",
        "supports_links",
        "links_to_original_comment",
        "links_to_original_website",
        "links_to_original_author_profile",
    )
    return {name: name != "links_to_original_author_profile" for name in names}


@dataclass
class Config:
    domain: str = "localhost.example"
    database: str = field(default_factory=lambda: str(Path.cwd() / "data" / "oncf.sqlite"))
    key_id: str = "ed25519-1"
    secret_key: str = ""
    public_key: str = ""
    admin_token: str = ""
    automatic_federation: bool = True
    requests_per_minute: int = 600
    contact_emails: list[str] = field(default_factory=list)
    languages: list[str] = field(default_factory=lambda: ["und"])
    trusted_proxies: list[str] = field(default_factory=list)
    additional_keys: list[dict] = field(default_factory=list)
    capabilities: dict[str, bool] = field(default_factory=default_capabilities)

    def validate(self) -> None:
        domain(self.domain)
        contacts(self.contact_emails)
        if set(self.capabilities) != set(default_capabilities()) or any(
            type(value) is not bool for value in self.capabilities.values()
        ):
            raise ValueError("Every standard capability must have a boolean value.")
        if (
            not self.capabilities["supports_new_comments"]
            or not self.capabilities["supports_deletions"]
        ):
            raise ValueError("Mandatory ONCF capabilities cannot be disabled.")
        if type(self.requests_per_minute) is not int or self.requests_per_minute < 0:
            raise ValueError("ONCF_REQUESTS_PER_MINUTE must be a nonnegative integer.")
        if (
            not self.key_id
            or any(char in self.key_id for char in "\r\n,")
            or self.key_id != self.key_id.strip()
        ):
            raise ValueError("ONCF_KEY_ID must be a nonempty, header-safe identifier.")
        if not isinstance(self.languages, list) or any(
            not isinstance(item, str) for item in self.languages
        ):
            raise ValueError("ONCF_LANGUAGES must be a JSON array of strings.")
        for network in self.trusted_proxies:
            ipaddress.ip_network(network, strict=False)

    @classmethod
    def environment(cls):
        config = cls()
        mapping = {
            "ONCF_DOMAIN": "domain",
            "ONCF_DATABASE": "database",
            "ONCF_KEY_ID": "key_id",
            "ONCF_SECRET_KEY": "secret_key",
            "ONCF_PUBLIC_KEY": "public_key",
            "ONCF_ADMIN_TOKEN": "admin_token",
        }
        for name, attribute in mapping.items():
            if name in os.environ:
                setattr(config, attribute, os.environ[name])
        if "ONCF_AUTOMATIC_FEDERATION" in os.environ:
            value = os.environ["ONCF_AUTOMATIC_FEDERATION"].lower()
            if value not in {"true", "false", "1", "0"}:
                raise ValueError("ONCF_AUTOMATIC_FEDERATION must be true or false.")
            config.automatic_federation = value in {"true", "1"}
        if "ONCF_REQUESTS_PER_MINUTE" in os.environ:
            config.requests_per_minute = int(os.environ["ONCF_REQUESTS_PER_MINUTE"])
        for name, attribute in {
            "ONCF_CONTACT_EMAILS": "contact_emails",
            "ONCF_LANGUAGES": "languages",
            "ONCF_TRUSTED_PROXIES": "trusted_proxies",
            "ONCF_ADDITIONAL_KEYS": "additional_keys",
        }.items():
            if name in os.environ:
                value = parse_json(os.environ[name])
                if not isinstance(value, list):
                    raise ValueError(f"{name} must be a JSON array.")
                setattr(config, attribute, value)
        if "ONCF_CAPABILITIES" in os.environ:
            value = parse_json(os.environ["ONCF_CAPABILITIES"])
            if not isinstance(value, dict):
                raise ValueError("ONCF_CAPABILITIES must be a JSON object.")
            config.capabilities.update(value)
        config.validate()
        return config
