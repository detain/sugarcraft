# candy-discord — program spec of record (bundle excerpt)

**Provenance.** The channel-bundle program law lived in `code-chat.md` §§7–12 at the
codechat program root — an untracked working file that has since been deleted with
that program's checkout. This document is the bundle's local spec of record: each
section below restates, from the implementation's own binding docblocks, the rule
the code honors at its cited sites. It is an excerpt scoped to what this bundle
implements; the full program history (research, rulings, review trail) is not
reproducible from this repo and is host scope. Cite as `docs/SPEC.md §N.N`.
Source: `code-chat.md` §§7–12.

## §2.3 — Redaction and session grammar

Configured secrets are redacted from everything the bridge displays or logs.
Serve session names created on a user's behalf carry the session-name grammar
stamp, so a channel-created session is recognizable at the serve surface.

## §6.4 — Inbound text is untrusted

Text arriving from a chat platform is untrusted input. It rides the
prompt fence like any other payload, and what the host reads in it as a
command, a leading `!`, a mention or a host command, is the host's to judge.

Every prompt and command goes to the host with the right of the person who
sent it: `named` (on the approver list), `open` (nobody is named, so anyone
served may answer once) or `none`. The host judges by that word, so it is
worked out for each message. A prompt with words of several people carries the
lowest right among them, as in a collected batch. While approvals fail closed
(§7.9) the word is `none` for everybody.

What the host refuses with a sentence for the person (a command that needs a
named approver, a `!` line a rule denies) reaches the chat as that sentence.
Any other failure gets a general line, and its text stays in the log.
A refusal or an error quotes what somebody typed, so nothing in it may turn into
a link, a mention or formatting: every character Discord could read as markup is escaped.
It is one message, shortened to fit. The answer of a command such as `/model` or
`/rename` is literal too, at once and late, since it repeats what was typed; it
may take several messages. A command that has to wait for the running turn says so.

Some answers come after the message was taken: the output of a `!` line, the
answer of a command that waited in the queue, a refusal of something queued.
The host marks those `message.created` rows with `chatReply` (`shell_output`,
`command_output`, `refused`) and the router posts them for the whole
conversation, redacted and chunked like a reply. Shell output is a code block
its content cannot close, with direction marks written out (`\u202e`). More than 40 lines or 4000 characters are cut, with a
note. A row without the field, or with a word this version does not know, is
not shown.

## §7 — The channel face

A bundle face is one account's front door: gateway dispatches in, REST out.
The face never grows a server surface of its own; the host process owns serving.

## §7.1 — Endpoints and the messageContent posture

The API root and gateway URL resolve from settings with environment overrides
(`DISCORD_API_URL`, `DISCORD_GATEWAY_URL`); the version lives in the URL root.
When the `messageContent` intent is declined at configuration or discovered-refused
by Discord (the 4013/4014 ladder), the face starts — and stays — in the degraded
mention-only posture, forced EVERYWHERE with no per-guild override.

## §7.2 — Gateway v10 and token custody

The gateway session is v10 over WSS: hello → identify → heartbeat → dispatch,
with resume. The `?v=10&encoding=json` pair is a contract; the READY payload's
version field is not trusted. Bot tokens live in the 0600 channel store; the
environment fallback applies to the default account only.

## §7.3 — DM pairing

Pairing is the default DM gate: an unpaired peer receives a pairing code and
never reaches the model. Codes are eight characters drawn from an unambiguous
alphabet (no `0/O/1/I`),
live one hour, at most three are pending per peer, and at most one reminder
leaves per hour. An approver redeems a code with `/pair grant <code>`; the
approved allowlist lands in the user-tier store file, never in config.json.
Codes are redaction secrets the moment they are minted. The pairing surface is
account-local: a code answers only at the account that issued it, and webhook
or integration posts are never treated as a human peer.

## §7.4 — Bot-loop floor and the guild door

Our own messages are ALWAYS ignored. `allowBots` is three-state: `true` admits
bots, `false` refuses them, `"mentions"` admits a bot only when it addressed
us. Other-mention tokens are stripped so the transcript carries no addressing
noise. Guilds follow the `groupPolicy` allowlist with per-guild
`requireMention` (default true), `allowChannels`, and `ignoreOtherMentions`.

## §7.5 — Threads, ephemerality, single-use cards

One thread, one session: a thread's channel id IS the conversation key.
Outbound replies carry `message_reference` so they stay inside the thread that
asked. The idle-hours archive sweep proves thread-ness with a GET before its
PATCH. Approval cards are single-use: answering retires or disables the
presented prompt, and the expiry timer retires it when nobody answers.
Interaction answers are ephemeral by default.

## §7.6 — Command vocabulary

Native slash commands deploy with a global PUT on boot (owner ruling D7=7a),
AND every slash word keeps a text fallback that works through the degraded
window and for hand-typed commands.

## §7.7 — Limits and rate posture

A Discord 429 surfaces as a `RestException` with its Retry-After logged; the
bundle never sleeps or retries in-band; only an approval waits for it once (§7.9). Outbound text is chunked under the
declared 2000 UTF-16 units / 17 lines before it reaches the face. Embeds are
suppressed when configured, and `allowed_mentions.parse = []` so model output
cannot ping humans.

## §7.8 — Media intake

At most four images and two PDFs ride a message, capped by declared AND
actually-fetched bytes. Downloads reserve against an account-wide batch budget,
media rides settled batches (nothing is fetched before admission), and every
skip is disclosed to the asker, names-only.

## §7.9 — Approval presentation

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
second answer. Shown means that Discord took the message. If it refuses the card,
the same prompt goes out as text with the `/approve` line, after a rate limit
once its time is up; if the text fails too, the next `/approve` or reconnect
shows the ask again.

The card is a components-v2 message: a container (17) with text displays (10),
which hold together at most 4000 characters, and an action row (1) of buttons
(2) in the styles success (3), primary (1) and danger (4). Such a message has no
`content` and no `embeds`, and a button has no field for who may press it: the
router-side check is the door. A text display is markdown, so everything from
the ask is escaped, and the call is in a code block it cannot close. See
https://docs.discord.com/developers/components/reference.

Render-once: the bridge's presented-asks gate is upstream of the face. With
an empty roster and no `approvals.open: true` opt-in, approvals fail closed:
every answer — bound click or text, once or deny — is refused with a notice to
the asker, and the posture is announced once at boot (owner ruling D-1(b)). The
prompt offers none of them then: it has no buttons and no `/approve` line, but a
note that says approvals are closed.
With the explicit `approvals.open: true` opt-in any paired user in the asking
conversation may answer once/deny and `always` is refused. With a roster, an
answer by someone who is not on it is ignored, whatever its verdict: the host
never hears of it, the ask stays open for an approver, and the person is told
once per ask, where they answered. The text fallback
line is never a silent bypass. The card's answer window self-clamps to the core expiry ceiling
(§11.6).

## §7.10 — Slash deployment lifecycle

The slash roster deploys on the face's boot lifecycle, and disabling or
removing a face walks the deployment back.

## §7.11 — Multi-account

Accounts are discovered from the store; `accounts.<id>.*` override rows win
over the shared configuration. The account id rides the conversation key, so
two accounts on one instance never share a keyspace. The approver roster is one
for the whole channel: `approvals.approvers` or `approvalRoster` in an account's
row has no effect and is named at start like a key nothing reads.

A settings key nothing reads, at the top, in a section or in an account's row,
is named once at start in the log (`channels.discord.unknown_setting`), without
its value.

## §9.1 — Key grammar

Every bound conversation carries the key
`<platform>:<account>:<channel-or-thread-id>`. DMs follow the `dmScope`
ladder (default: per peer). With `main` every DM sender shares one
session. What comes after the message was taken (a late answer, an approval, a
reply after a restart) goes to the chat that wrote last, which may be somebody
else's. Use it only where everybody who may write to the bot may read all of it.

## §9.2 — Queue vocabulary

Arrival uses one vocabulary — `steer`, `queue`, `collect`, `interrupt`. The
collect gate debounces a 500 ms window capped at 20 items, the window opens
when the FIRST item arrives, and only plain text merges: a text that begins like
a command (`!`, `/`, `mcp auth`) keeps its place but goes alone. Texts that go as
one get the first line `Messages sent together:`.

## §9.3 — One rule per platform

A session's next turn is delivered to whichever platform its conversation
belongs to; the busy×mention matrix maps onto the §9.2 vocabulary.

## §9.4 — Shared composition

All platform faces receive text ALREADY chunked under the face's declared
ceiling. Redaction rides the outbound door. Serve media caps forbid surprise
merges.

## §9.5 — Log and echo hygiene

Every log line is content-free: event name plus scalars, never message
bodies. Outbound surfaces never repeat a secret the channel does not already
own — the pairing confirmation does not echo the code.

## §9.6 — Approval binding

The clicker's identity comes from the authenticated interaction itself and is
filtered against the configured approver roster before anything is answered;
a click by anybody else leaves the ask open.

## §11 — Ship form

P2: the bundle is trusted code running INSIDE the candy-code host process via
a channel entrypoint — not a standalone server (program ruling D2, no
composer install step for the host).

## §11.6 — The co-TTL pair

The core refuses an open approval at `PendingAsk::EXPIRY_SECONDS` (1800 s)
from `askedAt`; a channel card's advertised window follows that ceiling —
silently in the safe direction, loudly refusing when a configured window
would lie about how long an answer stays valid.
