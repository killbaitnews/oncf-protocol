# OEP: Optional cross-origin replies

**Identifier:** `OEP-cross-origin-replies` (provisional; number assigned during review)  
**Status:** `proposed`  
**Discussion:** [#10](https://github.com/rafapedroche/oncf-protocol/discussions/10)  
**Baseline:** ONCF `1.0.0-draft.3`  
**Target:** A future explicitly identified draft, subject to acceptance  
**License:** [CC BY 4.0](../LICENSE); original protocol author: Rafael Pastor

## Problem

Section 6 says a reply MUST refer only to a parent from the same
`original_domain`, and that a platform MUST NOT create an origin reply to a
federated comment from another domain. A reader of website B can see a
comment that originated on website A, but cannot answer it. If B lets the
reader write a reply anyway, the reply exists only on B: A's author never
sees it, and the thread splits in two. In practice the reply may also reach A
later as a standalone comment with no `in_reply_to`, indistinguishable from
any other comment.

This proposal does not change the current specification or imply acceptance.
The normative language below applies only if incorporated into a future draft.

## Summary

An **optional** capability, `supports_cross_origin_replies`, lets a reply
refer to a parent comment of another origin when both websites have agreed it
manually and bilaterally.

The reply remains an ordinary comment of the website where it was written. It
is stored and displayed there, and it is also sent, as an ordinary `create`,
to the origin of the parent comment and to no other website. No operation
relays another origin's content.

## Behaviour

Let B be the website where a reader writes the reply, and P the parent comment,
which originated on website A (`in_reply_to` = `P-id@A`, with A different
from B).

**Sender (B)**

1. B creates and stores the reply locally, with its own `id` (`uuid@B`),
   `original_domain` = B, `in_reply_to` = P's ID, and `news_url` equal to P's.
   B displays it under P and stays authoritative for its updates and deletion.
2. B sends the reply to A as any other `create`, in B's own sequence for that
   comment. Sending it only to A restricts the federation destination; the
   reply stays stored and visible on B even if A never accepts it.
3. B SHOULD offer a reply to a comment of A only if the capability is agreed
   between B and A. Otherwise the reader believes they are answering A's
   author and A never sees the reply. This is interface guidance; a receiver
   cannot verify it.
4. Updates and deletes of the reply follow Section 7 unchanged and are sent by
   B to A.

**Receiver (A)**

A *cross-origin reply* is a `create` whose `in_reply_to` belongs to the
receiver's own domain and whose sender is a different domain. Other replies are
unchanged: a reply to a parent of the sender's own domain is accepted as today,
and a reply whose parent belongs to neither the sender nor the receiver (a third
domain) keeps the draft.3 outcome: a final rejection, 400 rejected/
`invalid_request`, during validation, because it violates the same-origin
restriction of Section 6. It consumes no sequence. This proposal does not
change it.

For a cross-origin reply, the receiver:

- **Capability.** Rejects it with 400 rejected/`unsupported_capability` if the
  capability is not agreed with the sender. This is a final rejection at step 4
  of Section 7.5 and does not consume a sequence.
- **Blocking.** Handles a blocked author exactly as Section 10 says.
- **Parent.** Stores and displays the reply if the parent is known and
  displayable. If the parent is known to be deleted, see "Deleted parents"
  below. If the receiver never had a comment with that ID, it ignores the
  reply with `reply_target_unknown`, as Section 7.7 says. The receiver is the
  origin of the parent, so no reply is held waiting for a parent to arrive.
- **`news_url`.** While the receiver holds the parent's canonical `news_url`,
  the reply's `news_url` MUST equal it as the receiver stored it. A mismatch is
  a final rejection: 400 rejected/`invalid_request`. The comparison needs that
  stored value, so for a parent reduced to a minimal deletion tombstone, which
  does not guarantee it, see the open question under "Deleted parents" below.
  Link mappings (`local_news_url`, relationship link rules) apply to the reply
  as to any comment and never change which parent it refers to.

The receiver does not forward the reply. An operation is sent only by the origin
of its comment (Section 7.5, step 1), so there is no relaying and no loops.

## Deletes and tombstones

Section 7.4 is unchanged: a valid delete applies immediately, even if the create
never arrived, and leaves a tombstone so that a delayed create cannot resurrect
the comment (Sections 7.5 and 7.6). B MAY therefore send a delete for a
cross-origin reply to A even when it cannot tell whether A admitted the create,
for example because the response was lost. This OEP adds no condition on sending
a delete.

## Display and threads

A reply is shown under its direct parent when the receiver holds that parent or,
for a reply already stored, its deletion marker. Ancestors further up are not
required. This proposal defines no ancestor chain and no backfill: enabling the
capability later does not bring in older comments or replies.

Conversations remain bilateral. A cross-origin reply is delivered only to the
origin of its parent, so a website that holds the parent but is not its origin
never receives the reply. Each website shows the comments it stores, and a
thread may continue on other websites that a reader cannot see. Implementations
SHOULD tell readers when that can happen.

Example: a reader on B replies to comment P of A. B stores and shows the reply
and sends it to A, which shows it under P. A website C that shows P because it
received it from A does not receive the reply and does not show it.

## Replies to replies

Allowed, with no depth limit in the protocol. `in_reply_to` is immutable
(Section 7.3), and the rules above apply to each reply with its own direct
parent. An implementation MAY limit the depth it displays.

## Deleted parents and withdrawn capability

- **Deleted parent.** Replies already stored stay (Section 6). For a new reply
  to a parent known to be deleted, what the receiver still holds decides:
  - It still holds the parent's canonical `news_url` (for example because it
    keeps the deleted comment's metadata): the `news_url` comparison applies as
    usual. If it matches, the reply MAY be accepted and is shown as in Section 6
    ("Original comment deleted"), without revealing the parent's content or
    author. A mismatch is 400 rejected/`invalid_request`.
  - Only a minimal tombstone remains, without the parent's `news_url`: this is
    an **open question** and this proposal does not define the outcome. The
    receiver cannot verify that the reply refers to the same article. Possible
    approaches include accepting the reply without that check, rejecting it
    because the check cannot be completed, or retaining enough metadata to
    perform the check after deletion. These are options for discussion, not
    agreed protocol behaviour. Until it is settled, different sites could handle
    the same reply differently, and a reply stored locally by the sender might
    not be accepted by the parent's origin. The behaviour needs to be settled
    before this proposal is incorporated into a future protocol version.
    Replies already stored are unaffected.
- **Capability disabled or withdrawn.** Stored replies stay. New cross-origin
  replies are not sent or accepted for that relationship; creates and updates
  for them are rejected with `unsupported_capability` without reserving a
  sequence, as Section 7.3 does for unsupported update types. Deletes are always
  processed (Section 7.4). Capability changes apply at first admission
  (Section 15.3), and a capability refresh MUST NOT silently change the manual
  agreement.

## Changes to the specification

If accepted, a future draft would change:

- **Section 6.** Both sentences get the exception "unless
  `supports_cross_origin_replies` is agreed for the relationship". The reply is
  created and kept locally by its origin and sent to the origin of the parent
  as an ordinary `create`.
- **Section 7.5.** No new step. The capability check belongs to step 4
  (capabilities), and the parent check stays in the processing of the create
  (Section 7.7). Ordinary same-origin replies remain available without the
  capability.
- **Section 15.2.** New optional capability `supports_cross_origin_replies`.
  Like the `links_to_*` flags, it MUST be `false` in health until the bilateral
  agreement exists. A missing field means `false`, and peers on older versions
  MUST ignore it.
- **Section 18.** `unsupported_capability` also covers a cross-origin reply
  `create` without the agreed capability. A `draft.3` receiver answers these
  replies with `invalid_request` under Section 6; senders treat both as
  permanent.
- **CONFORMANCE.md.** Optional; Core conformance does not change.

## Compatibility

Optional and off by default. There is no new operation type and no new envelope
field. A website that does not implement it keeps today's behaviour. Enabling it
is a manual, bilateral decision recorded locally, as for link rules. The change
targets a distinct future protocol version and is not meant to be applied to
`1.0.0-draft.3`.

## Security and privacy

- **Abuse.** Blocking by `(original_domain, author_id)` (Section 10) is checked
  before anything is displayed. A peer can be paused or rejected at any time,
  and Section 20 rate limiting applies.
- **Moderation.** A can delete or hide any reply to its comments locally, and
  only peers that agreed the capability with A can send one.
- **Exposure.** The reply, its author name and the ID of the parent comment go
  to the origin of that parent, which already has the parent. Nothing goes to
  other peers.
- **No relaying, no new trust.** Nobody receives content from an origin that is
  not the sender.

## Out of scope

Delivering a reply to other peers that hold the parent. It would change who
receives a reply and what is disclosed, and needs its own discussion. This
proposal does not require it and does not conflict with it.

## Test vectors

Reference cases for receiver behaviour are in
[OEP-cross-origin-replies.vectors.json](OEP-cross-origin-replies.vectors.json).
They are ordered reference cases, like
[FEDERATION_SCENARIOS.json](../FEDERATION_SCENARIOS.json); they are not signed
exchanges and are not an interoperability proof. A test between two
implementations is still to be done.
