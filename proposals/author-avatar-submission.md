# Author-avatar proposal: submission material

These texts are prepared for manual submission. Nothing has been posted.

## Suggested discussion reply

Thanks for the detailed feedback. Yes, I would be happy to document the
existing KillBait extension and prepare a short OEP for a future draft.

I agree with treating the avatar as per-comment metadata: content updates
may replace it when `supports_edits` is supported, omission preserves the
previous value, and an explicit `null` removes it. An avatar-only change
would include `updated_at`, without requiring a text change. There would
be no implied update to all previous comments, and keeping a URL would
not guarantee an immutable image snapshot.

The draft also keeps presentation optional, makes unusable metadata and
image-loading failures non-fatal to otherwise valid comments, and applies
the existing HTTPS URL limits and image-fetching safeguards, including
redirect and resolved-address validation. Receivers remain free to avoid
direct remote loading, use a protected proxy/cache, or display a default.

I have prepared the extension documentation and a draft OEP covering
update/removal behaviour, compatibility, migration, and examples. The
documents distinguish the extension's existing behaviour from the proposed
standard semantics, and introduce no change to the current wire version.

## Suggested draft PR title

docs: document KillBait avatar extension and propose optional author_avatar_url

## Suggested draft PR description

Federated comments currently have no standard avatar field. This draft
documents KillBait's existing `comment.x_ext.author_avatar_url` extension
and proposes an optional `comment.author_avatar_url` for a future ONCF draft.

The OEP defines per-comment replacement and explicit `null` removal through
content updates, preservation on omission, optional presentation, non-fatal
avatar failures, HTTPS and image-fetching safeguards, and reader-privacy
controls. It includes examples and migration guidance for strict validators.

The current specification, protocol version, runtime implementations, and
fixtures are unchanged. Existing extension behaviour is documented separately
and is not presented as already supporting the proposed removal semantics.

Validation: checked local Markdown links and parsed the JSON examples;
compared the extension description with the current KillBait implementation.
No runtime tests were run because this change only adds documentation.

Related discussion: https://github.com/rafapedroche/oncf-protocol/discussions/11

## Before submitting

Open the PR as a draft containing the documentation changes. Add its actual
URL to the discussion reply before posting it. Both documents are proposals
for review, not evidence that the field has been accepted or standardized.
