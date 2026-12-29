
# Optional author avatar examples

**Protocol author:** Rafael Pastor  
**Contact:** [oncfprotocol@proton.me](mailto:oncfprotocol@proton.me)  
**Documentation license:** [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/) (see [LICENSE](../LICENSE))

## Scope

These examples illustrate the optional standard author avatar
field introduced in ONCF 1.0.0-draft.4.

The JSON objects below are comment fragments, not complete
operation envelopes or signed conformance fixtures.

All operations remain subject to the negotiated protocol version,
authorization, timestamp, sequence, and capability requirements.

Content updates require `supports_edits: true`.

## 1. Creation with an avatar

Inside an otherwise valid `create` operation:

```json
{
  "id": "c1@origin.example",
  "author_avatar_url": "https://cdn.example/avatars/alice.png"
}
```

The receiver may display the supplied avatar, suppress it,
or use a local default.

## 2. Avatar-only replacement

Inside an `update` operation with `update_type: "content"`:

```json
{
  "id": "c1@origin.example",
  "updated_at": "2026-12-23T12:00:00Z",
  "author_avatar_url": "https://cdn.example/avatars/alice-v2.png"
}
```

The supplied URL replaces the previous avatar for this comment.
No text modification is necessary.

## 3. Preservation during a text update

```json
{
  "id": "c1@origin.example",
  "updated_at": "2026-12-23T12:01:00Z",
  "content": "An edited comment."
}
```

The existing avatar association remains unchanged.

## 4. Unusable avatar during a content update

The following deliberately non-conforming sender value illustrates
receiver-side tolerance:

```json
{
  "id": "c1@origin.example",
  "updated_at": "2026-12-23T12:02:00Z",
  "content": "Another edited comment.",
  "author_avatar_url": "http://cdn.example/avatars/alice.png"
}
```

The receiver disregards the unusable avatar value and retains
the previous avatar association. Otherwise valid content and
timestamp changes are processed normally.

## 5. Explicit removal

```json
{
  "id": "c1@origin.example",
  "updated_at": "2026-12-23T12:03:00Z",
  "author_avatar_url": null
}
```

The receiver removes the supplied avatar association and any
legacy avatar fallback associated with this comment.

A local default avatar may be displayed.

## References

- [Protocol specification](../SPECIFICATION.md)
- [Implementation guidance](../IMPLEMENTATION.md)
- [Accepted author avatar OEP](../proposals/OEP-author-avatar-url.md)
- [Legacy KillBait avatar extension](../extensions/killbait-author-avatar.md)
