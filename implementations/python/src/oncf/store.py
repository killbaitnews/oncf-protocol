"""Durable atomic state transitions backed by SQLite WAL."""

from __future__ import annotations

import json
import sqlite3
import threading
from pathlib import Path
from typing import Callable, TypeVar

from .protocol import encode_json

T = TypeVar("T")


def section(state: dict, name: str) -> dict:
    return state.setdefault(name, {})


def entry(state: dict, name: str, key: str) -> dict:
    return section(state, name).setdefault(key, {})


class Store:
    def __init__(self, filename: str):
        self.filename = filename
        if filename != ":memory:":
            Path(filename).absolute().parent.mkdir(parents=True, exist_ok=True, mode=0o700)
        self._lock = threading.RLock()
        self._db = sqlite3.connect(
            filename, timeout=10, isolation_level=None, check_same_thread=False
        )
        self._db.execute("PRAGMA journal_mode=WAL")
        self._db.execute("PRAGMA synchronous=FULL")
        self._db.execute("PRAGMA secure_delete=ON")
        self._db.execute(
            "CREATE TABLE IF NOT EXISTS state (id INTEGER PRIMARY KEY, document TEXT NOT NULL)"
        )
        self._db.execute("INSERT OR IGNORE INTO state VALUES(1, '{}')")

    def transaction(self, action: Callable[[dict], T]) -> T:
        with self._lock:
            self._db.execute("BEGIN IMMEDIATE")
            try:
                state = json.loads(
                    self._db.execute("SELECT document FROM state WHERE id=1").fetchone()[0]
                )
                result = action(state)
                self._db.execute(
                    "UPDATE state SET document=? WHERE id=1", (encode_json(state).decode(),)
                )
                self._db.execute("COMMIT")
                return result
            except BaseException:
                self._db.execute("ROLLBACK")
                raise

    def close(self) -> None:
        with self._lock:
            self._db.close()
