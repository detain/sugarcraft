# candy-msteams — program spec of record (bundle excerpt)

**Provenance.** The channel-bundle program law lived in `code-chat.md` §§7–12 at the
codechat program root — an untracked working file that has since been deleted with
that program's checkout. This document is the bundle's local spec of record: each
section below restates, from the implementation's own binding docblocks, the rule
the code honors at its cited sites. It is an excerpt scoped to what this bundle
implements; the full program history (research, rulings, review trail) is not
reproducible from this repo and is host scope. Cite as `docs/SPEC.md §N.N`.
Source: `code-chat.md` §§7–12.

## §2.3 — Redaction roster and session grammar

Configured secrets (app passwords, tenant ids, the serve token) plus
runtime-issued pairing codes are redacted from everything the bundle displays
or logs. Serve session names created on a user's behalf carry the session-name
grammar stamp, so a channel-created session is recognizable at the serve
surface.

## §6.4 — Inbound text is untrusted

Text arriving from the platform is untrusted input. It rides the
prompt fence like any other payload, and what the host reads in it as a
command, a leading `!`, a mention or a host command, is the host's to judge.

Every prompt and command goes to the host with the right of the person who
sent it: `named` (on the approver list), `open` (nobody is named, so anyone
served may answer once) or `none`. The host judges by that word, so it is
worked out for each message. A prompt with words of several people carries the
lowest right among them: a collected batch, quoted group chat, thread replies.
An author nobody can name counts as `none`.
Each quoted message is one line, `name: text`: line breaks, control characters
and direction marks become a space, and the name has no colon and at most 64
characters, so nobody can write a line for somebody else.

What the host refuses with a sentence for the person (a command that needs a
named approver, a `!` line a rule denies) reaches the chat as that sentence.
Any other failure gets a general line, and its text stays in the log.
A refusal or an error quotes what somebody typed, so nothing in it may turn into
a link, a mention or formatting: it is sent in Teams' `plain` format, with addresses broken so that no client links them.
It is one message, shortened to fit. The answer of a command such as `/model` or
`/rename` is literal too, at once and late, since it repeats what was typed; it
may take several messages. A command that has to wait for the running turn says so.

Some answers come after the message was taken: the output of a `!` line, the
answer of a command that waited in the queue, a refusal of something queued.
The host marks those `message.created` rows with `chatReply` (`shell_output`,
`command_output`, `refused`) and the router posts them for the whole
conversation, redacted and chunked like a reply. Shell output is a code block
its content cannot close, sent in the `extendedmarkdown` format: Teams documents
code blocks for no other, and `markdown` would make links and pictures in the
output live. Microsoft does not list the clients that show it, so try it in the
desktop, web and phone clients your people use. Direction marks in the output
are written out (`\u202e`). More than 40 lines or 4000 characters are cut, with a
note. A row without the field, or with a word this version does not know, is
not shown.

## §7.1 — State files are private at birth (D4)

The bridge state store (the SessionMap SQLite ledger of bindings, reply-address
refs and the inbound dedupe ledger) opens 0600 in the user tier. The rule
extends past the main file: in WAL mode SQLite creates the `db-wal`/`db-shm`
sidecars at the first write in the shape of the process UMASK, and they carry
the very rows the main file is kept private for until checkpointed away — so
the constructor re-asserts 0600 on every piece that exists, fresh or reopened
(cc-review-1111 register B-52).

## §7.2 — Trust-tier placement

The DM policy door and the approved-user roster are credential-shaped state:
they live in the 0600 user-tier channels store, never in the repository tier
(`config.json`), so a cloned repository can never widen a channel.

## §7.3 — DM pairing (shared law, restated verbatim)

Pairing codes are minted by a stranger's first DM: the pairing notice carries
the code — eight characters, single-use, valid one hour, at most three pending
at a time and one reminder per hour — and an approver redeems it with
`/pair approve <code>` in a DM of their own. The notice carrying a code is the code's ONE legitimate
surface (redaction keeps an in-place roster exception at mint time); the
approved roster is the user-tier allowlist behind the DM door. Pairing is an
approver's act: the roster that answers tool asks owns admission. A message
whose author is our own bot is never admitted as a peer.

## §7.4 — Bot-loop floor

The bot's own posts are ALWAYS ignored; other bots are governed by
`access.allowBots` (`true` admits them, the default mentions-only posture
drops posts addressed to somebody else so the transcript carries no
addressing noise).

## §7.5 — Approval buttons are single-use

A presented approval retires the moment it is answered — an already-answered
ask can never be clicked a second time into a second verdict.

## §7.6 — The shared command roster

Chat commands are one identical vocabulary in both channel bundles. Commands
the platform serves natively (or not at all) stay out of the roster.

## §7.7 — Per-platform chunk ceilings

The face declares the chunk ceiling its platform tolerates; composition is
the shared law (§9.4), sizing is the platform's own.

## §7.8 — Media budget

Attachment bytes ride an explicit down-select budget; overflow is disclosed,
never silently dropped.

## §7.9 — Approval presentation posture

What an approver is shown is what runs, or the chat offers no way to allow it.
The prompt (`SugarCraft\Plugins\Bridge\ApprovalPrompt`) gives every argument of the
call a line of its own, what runs first and the agent's own description last,
with each value as JSON. Letters of one language stay readable there; what is
invisible, passes for ASCII or changes the order on the line is written as
`\uXXXX` (`ReadableJson`), and so are right-to-left scripts, emoji and short
words made only of letters that look Latin. If the call does not fit one message, or a secret was
taken out of it, or it is not valid text, or the host kept it back, the prompt
says so and offers only Deny; the session itself (terminal, web) can still allow
it. An answer that would be refused is not on offer: "always" needs a named
approver, a host that offers it and a scope, which is shown, and a question of
the agent can only be declined here.
`/approve <askId> once|always` follows the same rule as the buttons: an ask that
did not arrive where the answer comes from is shown there first and allowed by a
second answer. Shown means that Teams took the message. If it refuses the card,
the same prompt goes out as text with the `/approve` line, after a rate limit
once its time is up; if the text fails too, the next `/approve` or reconnect
shows the ask again.

`approvals.enabled: false` falls back to the same-chat `/approve` text (the
ask stays answerable, only the buttons go away); `target` restricts buttons
to dm or channel conversations; `sessionFilter`/`agentFilter` are regex
doors; `approvers` is the answer roster re-checked on EVERY answer, never
only in the card.

An answer by someone who is not on that roster is ignored, whatever its
verdict: the host never hears of it, the ask stays open for an approver, and
the person is told once per ask, where they answered. An answer without a user
id is ignored the same way, on an empty roster too.

## §7.11 — Multi-account

One face per account under the same platform: conversation keys carry the
account segment, routing is `<platform>:<account>` with a bare-platform
fallback for keys whose account lost its face, and `accounts.<id>` config
rows override everything above per account. The approver roster is one for the
whole channel: `approvals.approvers` or `approvalRoster` in an account's row has
no effect and is named at start like a key nothing reads.

A settings key nothing reads, at the top, in a section or in an account's row,
is named once at start in the log (`channels.msteams.unknown_setting`), without
its value.

## §7.12 — Access control

With `authorization.enabled`, who may do what comes from the operator's own directory
(`SugarCraft\Plugins\Authorization`). The rules:

- **One way in.** Every inbound activity of a person passes `AccessDoor` before anything of it is stored,
  claimed, shown or sent: messages, commands, card answers in both shapes Teams may send them in. The
  greeting on install is the one exception. It names no setting, and neither does anything else the chat
  hears: that a room isn't served, and its id, is only in the log. A pairing code is for people who are let in.
- **From Teams only.** Whoever has the bot's other channels, such as a web chat, can claim to be anybody there.
  So `channelId` has to be `msteams`, the conversation has to have a type (only `personal` is a direct
  message), and the token's `serviceurl` has to be the activity's `serviceUrl`, because that is where the bot
  asks who the sender is. Anything else is dropped and logged.
- **One way out.** The router reaches the host only through `PeopleServeClient`, which makes a call for a
  named speaker with a current allowed decision, or not at all. A host call added later that names nobody
  is refused.
- **Order.** Messages of a conversation are handled in the order they arrived, however long a lookup
  takes. Card answers don't wait in that line. At most 20 messages wait for one conversation.
- **Identity.** A person is the Entra object id of a signed activity plus what Teams answers about that
  member. The answer counts for the Teams user and the service it was asked about, and for nobody else who
  names the same object id. Missing fields, another object id or tenant, anonymous members and guests (unless allowed) are
  refused. A display name decides nothing.
- **No is the default.** Unknown, unclear, late and failed all refuse. The chat gets one sentence without a
  reason, at most one per person, conversation and hour, or none with `onRefused: silent`; the reason goes to
  the log. This includes clicks where the bot serves nobody.
- **Rights end.** While a session works, everybody with rights in it is checked again every `cacheSeconds`.
  Somebody refused, changed or not confirmed loses what runs for them, and the chat is told.
- **No start without it.** Wrong settings, an unusable authorizer, a ties file that others can write, a host that can't hold a session to a
  person's rights, or `dmScope: main` keep the channel from starting.
- The approver roster (`approvals.approvers`) and `access.allowBots` have no say then. Quoted chat (§6.4)
  carries only people with a current allowed answer, under the name the directory has for them.

With it off, none of this runs.

## §8 — The Teams transport

The `sugarcraft/candy-msteams` channel root: Microsoft Teams dialogs over Bot
Framework activities, webhook-driven, replies out over REST.

## §8.1 — Endpoints and the trust door

The OAuth token root and the JWKS URL resolve from settings with environment
overrides (`MSTEAMS_AUTH_BASE`, `MSTEAMS_JWKS_URL`); empty means the Microsoft
defaults. The daemon's `/channels/msteams/…` mount is the only inbound door,
and there is NO platform dial to start — the webhook IS the connection. Bot
Framework JWT validation terminates inside the bundle (issuer, audience,
lifetime, signing keys), and with a tenant configured an activity whose
tenant does not match is refused. Nothing reaches the router unsigned.
The checks deliberately do not include a `jti` replay cache, so a verifiable
replay of a captured frame inside the 60-second clock leeway passes —
signing proves authenticity, not freshness.

## §8.2 — Credential placement

The Azure Bot `appId`/`appPassword`/`tenantId` triple lives only in the 0600
channels store. An optional `authTenant` names the token authority when it is
not `tenantId`: a multi-tenant registration mints against `botframework.com`,
while `tenantId` stays the directory GUID the tenant floor compares. Only a
directory GUID or `botframework.com` is accepted; anything else refuses the
start. The default account additionally honors `MSTEAMS_APP_ID`,
`MSTEAMS_APP_PASSWORD`, `MSTEAMS_TENANT_ID` and `MSTEAMS_AUTH_TENANT` —
bundle-side reads, default account only, and the store wins.

## §8.3 — Groups blocked by default

Group rows are keyed by Teams conversation id; NO row means the group or
channel is not served. Where served, `requireMention` (on by default) gates
turns, `groupPolicy: open` is the explicit opt-in, and the `degraded` posture
(operator declares the `ChannelMessage.Read.Group` RSC was declined) forces
mention-only even under `open`.

## §8.4 — The adaptive-card approval dialect

An approval becomes an adaptive card carrying the prompt of §7.9 and the
button row. Teams reads markdown in a text block, so everything from the ask is
in text runs of rich text blocks, which it shows as they are; a card stays under
25,000 bytes. Retiring a card REPLACES it with a plain one-line card (Teams
cannot delete). Cards are pure payload builders so the shape law is testable
offline.

## §8.5 — Message shape and the fast-ack law

Teams takes its chunk caps from config (`outbound.textChunkLimit`,
`outbound.maxLinesPerMessage`). The webhook answer is NOT the answer to the
model: the activity gets its fast ack, and the reply arrives later over
proactive REST.

## §8.6 — Replies ride the activity's serviceUrl

Outbound traffic goes to the conversation reference the INBOUND activity
carried — HTTPS on a Bot Framework host, validated per request. Teams replies
expire, so the durable `last_conversation` row is the re-key: proactive
traffic reads the stored reference, never a stale one.

## §8.7 — Media v1 scope

Platform-hosted attachment bytes only: HTTPS on the Bot Framework media
hosts, ≤4 images + ≤2 PDFs under `media.maxMb`, bound while streaming. A
Graph/SharePoint content url is refused with a disclosed note — delegated
consent is the P3.5 file-consent leg — never a silent drop, never a dial.
Inline attachment bytes in an activity are not v1.

## §9.1 — Key grammar

Every conversation the bridge binds carries
`<platform>:<account>:<channel-or-thread-id>`; personal chats resolve through
the `dmScope` ladder (`dm:main`, `dm:<peer>`, `dm:<chan>:<peer>`,
`dm:acc:<chan>:<peer>`). The grammar is documented for this bundle since P1.

With `main` every DM sender shares one
session. What comes after the message was taken (a late answer, an approval, a
reply after a restart) goes to the chat that wrote last, which may be somebody
else's. Use it only where everybody who may write to the bot may read all of it.

## §9.2 — The queue vocabulary

`steer` — the default: a mention while the turn runs piggybacks on it;
`interrupt` — a mention while busy cancels then sends; `collect` — plain
queued text coalesces behind the debounce gate (default window 500 ms, cap 20
prompts), and a text that begins like a command (`!`, `/`, `mcp auth`) keeps its
place but goes alone, and texts that go as one get the first line
`Messages sent together:`; `queue` — it waits its turn.

## §9.3 — The one rule

An incoming message is a prompt; an outgoing event is a reply. Delivery
choice maps idle → `queue`, busy + mention → `steer`, busy without mention →
`queue`.

## §9.4 — Shared outbound composition

All platform text arrives ALREADY chunked at the face; merges mid-stream are
forbidden — the serve media caps allow no surprise reassembly.

## §9.5 — The timer law

A throw escaping inside a periodic callback must not kill the loop: every
timer body is guarded, and housekeeping rides that guard — the inbound dedupe
ledger is pruned over a 7-day keep, and dead bindings and reply-address refs
sweep the same 6 h cadence over a 180-day keep (`SessionMap::BINDING_KEEP_DAYS`).

## §9.6 — Approval ask lifecycle

The card-side window of the co-TTL pair (see §11.6): an unanswered ask
expires after thirty minutes and its card retires; the verdict vocabulary is
`once | always | deny` (`deny` maps to an internal `reject` verdict).

## §11.6 — The co-TTL ruling

An approval ask and its host-side pending permission share ONE horizon
(1800 s): the card window and the core's `permission.pending` ceiling expire
together, so no card can outlive the verdict it offers, and an aged ask
refuses with its reason.
