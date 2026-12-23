<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, toRef, watch } from "vue";
import { useRoute } from "vue-router";
import HistorySearch from "./HistorySearch.vue";
import { t } from "../lib/i18n";
import { answersTo, commandsStartingWith, worksHere } from "../lib/commandRows";
import { useMentionSearch, type McpMention } from "../lib/mentions";
import type { CommandInfo, Delivery } from "../stores/session";
import { useSessionStore } from "../stores/session";
import { useConnectionStore } from "../stores/connection";
import {
    loadPromptHistory,
    onPromptHistoryCleared,
    pushPromptHistory,
} from "../stores/promptHistory";
import {
    documentsFromFiles,
    expandPasteChips,
    imagesFromFiles,
    MAX_PASTED_DOCUMENTS,
    MAX_PASTED_IMAGES,
    pasteChip,
    pasteNeedsCollapse,
    readDroppedDocuments,
    readPastedImages,
    type PastedDocument,
    type PastedImage,
} from "../lib/paste";
import {
    createDictation,
    dictationNoticeFor,
    dictationSupported,
    pickEngine,
    type Dictation,
    type DictationEngine,
} from "../lib/dictation";
import {
    encodeTakeBase64,
    RecorderError,
    recorderSupported,
    startTake,
    type ActiveTake,
    type Take,
} from "../lib/recorder";

const props = defineProps<{
    modelValue: string;
    busy: boolean;
    disabled?: boolean;
    /** Nothing can be sent right now: the last message is under way, or the connection is down. Typing goes on. */
    waiting?: boolean;
    commands: CommandInfo[];
    /** The turn was asked to stop at the end of its step. */
    stopping?: boolean;
    /** How many prompts wait behind the running turn. */
    queued?: number;
    /** The delivery offered first while a turn runs — the server's `queueMode` (`steer` unless set). */
    defaultDelivery?: Delivery;
    /** `fs.search` behind the `@` popup (WEB-5b); without it the composer is text-only. */
    searchFiles?: (query: string) => Promise<string[]>;
    /**
     * C-MCP-2.c: the `mcp.resources` roster behind an `@mcp:` partial. The
     * query is the partial after `mcp:`; the rows come filtered by
     * server/uri/name. Without it the `@` popup is file-only, as before.
     */
    searchMcpResources?: (query: string) => Promise<McpMention[]>;
    agentRoster?: () => string[];
    /**
     * B-24: the session channel — the prop wins. In-app SessionView passes the
     * routed id (`/s/:id` with `props: true`, so prop and route always agree);
     * the route read inside the component stays only as the documented
     * fallback for mounts that thread no prop, the way it was before.
     */
    sessionId?: string;
}>();
const emit = defineEmits<{
    "update:modelValue": [value: string];
    send: [text: string, delivery: Delivery, images: PastedImage[], documents: PastedDocument[]];
    rewind: [];
    stop: [mode?: "hard" | "soft", clearQueue?: boolean];
}>();

// C-CTX-2.d: the ghost prompt. A served `prompt.suggested` lives on the
// session store; a mount without a routed session (no id, or no pinia owner
// for one) simply never has an offer to show.
const route = useRoute();
const activeSessionId = computed(() =>
    typeof props.sessionId === "string" && props.sessionId !== ""
        ? props.sessionId
        : typeof route?.params?.id === "string"
          ? route.params.id
          : "",
);
const suggestion = computed<string | null>(() =>
    activeSessionId.value === ""
        ? null
        : useSessionStore(activeSessionId.value).state.suggestedPrompt,
);

const initialDelivery = (): Delivery => props.defaultDelivery ?? "steer";
const delivery = ref<Delivery>(initialDelivery());
const selected = ref(0);
const input = ref<HTMLTextAreaElement | null>(null);
let lastEscape = 0;

// While a turn runs the default is the server's `queueMode` — what the TUI's
// Enter does mid-turn (`steer` unless set); idle, a prompt just starts a turn.
watch(
    () => props.busy,
    (busy) => {
        if (!busy) delivery.value = initialDelivery();
    },
);
watch(
    () => props.defaultDelivery,
    () => {
        if (!props.busy) delivery.value = initialDelivery();
    },
);

/** `/` completion: the commands that do something here and have a `/name`. */
const suggestions = computed(() => {
    const match = /^\/([^\s]*)$/.exec(props.modelValue);
    if (!match) return [];
    return commandsStartingWith(
        props.commands.filter((c) => worksHere(c) && c.slash !== false),
        match[1] ?? "",
    );
});

// Every match is offered, not the first few: the list scrolls (see .suggest),
// and the highlighted row is kept in view as the arrow keys move through it.
const suggestList = ref<HTMLElement | null>(null);

watch(suggestions, () => {
    selected.value = 0;
});

watch(selected, async () => {
    await nextTick();
    suggestList.value?.querySelector<HTMLElement>("li.on")?.scrollIntoView?.({ block: "nearest" });
});

function complete(command: CommandInfo): void {
    emit("update:modelValue", `/${command.name.replace(/^\//, "")} `);
    input.value?.focus();
}

/** The images pasted since the last accepted send ({@link accepted}), as `session.send` wants them. */
const images = ref<PastedImage[]>([]);
/**
 * C-WEB-4.e: the documents (PDFs) dropped or picked since the last accepted
 * send, as `session.send`'s `documents` wants them. The same strip law as
 * images: capped at the server's count, cleared only on an accepted send.
 */
const documents = ref<PastedDocument[]>([]);
/** The hidden `<input type=file>` behind the Attach button (C-WEB-4.e). */
const fileInput = ref<HTMLInputElement | null>(null);
const { files, mcpMentions, agentMentions, completeFile, completeMcp, completeAgent } =
    useMentionSearch({
        modelValue: toRef(props, "modelValue"),
        slashCount: computed(() => suggestions.value.length),
        searchFiles: toRef(props, "searchFiles"),
        searchMcpResources: toRef(props, "searchMcpResources"),
        agentRoster: toRef(props, "agentRoster"),
        emit,
        focusInput: () => input.value?.focus(),
    });
watch([files, mcpMentions, agentMentions], () => {
    selected.value = 0;
});

/**
 * File of the long text pastes this draft has collapsed to chips
 * (C-WEB-4.a), chip text → payload, in paste order. The same machine the
 * TUI runs for ISS-051: the placeholder rides the draft, the payload waits
 * here, and `expandPasteChips()` puts it back at submit — the only reader
 * that treats the draft as sent text.
 */
const textChips = new Map<string, string>();
let pasteCount = 0;

function addImages(pasted: PastedImage[]): void {
    for (const image of pasted) {
        if (images.value.length < MAX_PASTED_IMAGES) images.value.push(image);
    }
}

function addDocuments(dropped: PastedDocument[]): void {
    for (const doc of dropped) {
        if (documents.value.length < MAX_PASTED_DOCUMENTS)
            documents.value.push(doc);
    }
}

/**
 * C-WEB-4.e: the Attach button opens a plain file picker; its answer is a
 * `FileList`, not clipboard items, so the kind filters convert through the
 * paste module's picker halves. Resetting `value` lets the very same file be
 * picked again after the user removes its chip.
 */
function pickFiles(): void {
    fileInput.value?.click();
}

async function onFilesPicked(event: Event): Promise<void> {
    const el = event.target as HTMLInputElement;
    const picked = el.files ? Array.from(el.files) : [];
    el.value = "";
    if (picked.length === 0) return;
    addImages(await imagesFromFiles(picked));
    addDocuments(await documentsFromFiles(picked));
}

/**
 * Insert at the caret, like the dictation insert: the parent owns the draft,
 * so the chip text leaves as an `update:modelValue` the way any keystroke does.
 */
function insertAtCaret(text: string): void {
    const value = props.modelValue;
    const el = input.value;
    if (el === null) {
        emit("update:modelValue", value + text);
        return;
    }
    const start = el.selectionStart ?? value.length;
    const end = el.selectionEnd ?? value.length;
    emit("update:modelValue", value.slice(0, start) + text + value.slice(end));
    input.value?.focus();
}

async function onPaste(event: ClipboardEvent): Promise<void> {
    const pasted = await readPastedImages(event.clipboardData);
    // C-WEB-4.e: a PDF on the clipboard is a document, not a skipped image.
    const dropped = await readDroppedDocuments(event.clipboardData);
    if (pasted.length > 0 || dropped.length > 0) {
        event.preventDefault();
        addImages(pasted);
        addDocuments(dropped);
        return;
    }
    // C-WEB-4.a: the TUI's collapse, client-side. A paste over the chip
    // thresholds is filed under a one-line placeholder instead of flooding
    // the textarea; short text still falls through to the browser's insert.
    // The `getData` duck-check keeps fixtures that only model image items
    // (the older paste tests) falling through untouched.
    const data = event.clipboardData as DataTransfer | null | undefined
    if (typeof data?.getData !== "function") return;
    const text = data.getData("text/plain");
    if (text === "" || !pasteNeedsCollapse(text)) return;
    event.preventDefault();
    const chip = pasteChip(++pasteCount, text.split("\n").length);
    textChips.set(chip, text);
    insertAtCaret(chip);
}

/**
 * C-WEB-4.a: dropping files over the composer is a paste that arrived by
 * mouse — a DataTransfer satisfies `ClipboardFiles` structurally, so the
 * drop shares the paste's reader, the MAX_PASTED_IMAGES strip, and (through
 * the image chips) the same command refusal on send. C-WEB-4.e adds
 * the document twin: the same drop fills the PDF strip under its own cap.
 *
 * Only a Files drag is ours to claim. Cancelling every drop would silently
 * break the browser's native text-drag into the textarea, so the types
 * guard answers synchronously, before any await, and a text/plain drag
 * falls through unpreventended for the browser to insert.
 *
 * M46 (cc-review-1111): the keyboard equivalent is the paste itself —
 * onPaste feeds the clipboard to the same two readers, so Ctrl+V attaches
 * images and documents without a mouse.
 */
async function onDrop(event: DragEvent): Promise<void> {
    if (!event.dataTransfer?.types?.includes("Files")) return;
    event.preventDefault();
    // C-WEB-4.e: the same drop feeds both strips — images through the paste
    // reader, PDFs through the document reader, each capped independently,
    // exactly how the server counts the two arrays.
    const [pasted, dropped] = await Promise.all([
        readPastedImages(event.dataTransfer),
        readDroppedDocuments(event.dataTransfer),
    ]);
    if (pasted.length === 0 && dropped.length === 0) return;
    addImages(pasted);
    addDocuments(dropped);
}

/**
 * Server laws mirrored as a disabled button, so a refusal never appears as a
 * mystery: attachments never ride a `/command` or `!bang` (the images leg
 * answers first, as the server checks it first). Every delivery carries them
 * mid-turn — the host queue holds attachments, so `queue` sends the whole
 * message at the settle and `steer` steers the text in with the attachments
 * following at the settle — so a running turn is no reason to block.
 */
const blockedReason = computed(() => {
    if (images.value.length === 0 && documents.value.length === 0) return "";
    if (/^[!/]/.test(props.modelValue.trim())) {
        if (images.value.length === 0)
            return t("web.composer.blocked_docs");
        return t("web.composer.blocked_images");
    }
    return "";
});

/**
 * M42 (cc-review-1111): the association half of the combobox contract. The
 * textarea keeps focus and `composer-opt-${selected}` already rides the
 * highlight, but assistive tech can only announce WHICH popup is open if the
 * combobox names it — so each suggestion list carries a stable id and this
 * computed picks the open one. The precedence mirrors the keydown popup math
 * exactly (commands > agents > mcp > files); undefined means no popup, and
 * Vue omits the attribute.
 */
const activeListId = computed(() => {
    if (suggestions.value.length > 0) return "composer-list-commands";
    if (agentMentions.value.length > 0) return "composer-list-agents";
    if (mcpMentions.value.length > 0) return "composer-list-mcp";
    if (files.value.length > 0) return "composer-list-files";
    return undefined;
});

/**
 * What another session's draft still holds. One composer serves every session
 * the page shows, so its attachments and collapsed pastes are put away with
 * the draft they belong to, and come back with it.
 */
interface Held {
    images: PastedImage[];
    documents: PastedDocument[];
    chips: [string, string][];
}
const held = new Map<string, Held>();

function swapHeld(id: string, previous: string): void {
    if (images.value.length + documents.value.length + textChips.size > 0) {
        held.set(previous, { images: images.value, documents: documents.value, chips: [...textChips] });
    }
    const back = held.get(id);
    held.delete(id);
    images.value = back?.images ?? [];
    documents.value = back?.documents ?? [];
    textChips.clear();
    for (const [chip, text] of back?.chips ?? []) textChips.set(chip, text);
}

/**
 * The server took a message of $sessionId: what rode it leaves the strips.
 * The parent says so, because an empty draft alone does not mean it: the text
 * may only have been deleted to type it anew.
 */
function accepted(sessionId: string, sentImages: PastedImage[], sentDocuments: PastedDocument[]): void {
    if (sessionId === activeSessionId.value) {
        images.value = images.value.filter((image) => !sentImages.includes(image));
        documents.value = documents.value.filter((doc) => !sentDocuments.includes(doc));
        return;
    }
    const other = held.get(sessionId);
    if (other === undefined) return;
    other.images = other.images.filter((image) => !sentImages.includes(image));
    other.documents = other.documents.filter((doc) => !sentDocuments.includes(doc));
}

// One watcher for both: another session's draft must not prune the pastes of
// the one that just left.
watch(
    [() => props.modelValue, activeSessionId],
    ([value, id], [, previous]) => {
        if (id !== previous) swapHeld(id, previous);
        // C-WEB-4.a: a placeholder the user deleted is no longer a chip —
        // its payload is dropped with it, so re-typing the same text later
        // is just typing, never a resurrection of the filed paste.
        for (const chip of [...textChips.keys()]) {
            if (!value.includes(chip)) textChips.delete(chip);
        }
    },
);

/** WEB-5a-i: the persisted ring (cap and dedupe live in `stores/promptHistory`). */
const history = ref<string[]>(loadPromptHistory(activeSessionId.value));
/** -1 while typing a fresh draft; ≥0 indexes `history` from the newest entry. */
let historyIndex = -1;
/** The draft recall interrupted, restored when recall walks back to the head. */
let draftBackup = "";

/**
 * WEB-6-P1: the ring was loaded once and lived only here, so a clear made in
 * another tab (sign-out, DevTools, the palette) left this copy standing — and
 * the next send re-persisted the whole pre-clear history from memory. The
 * subscription takes up what is stored the moment the ring is erased, here or
 * anywhere, or the server says whose page this is; unsubscribed on unmount.
 */
function takeUpHistory(): void {
    history.value = loadPromptHistory(activeSessionId.value);
    historyIndex = -1;
    draftBackup = "";
}
const stopHistoryCleared = onPromptHistoryCleared(takeUpHistory);
// What was typed into an incognito session is recalled in that one only.
watch(activeSessionId, takeUpHistory);
onBeforeUnmount(stopHistoryCleared);

function submit(): void {
    const text = props.modelValue.trim();
    if (text === "" || props.disabled || props.waiting || blockedReason.value !== "") return;
    // C-CTX-3.c: a `#` draft is answered by the quick-add offer, not sent.
    if (answerQuickAdd()) return;
    // C-WEB-4.a: the wire and the ring carry the expanded text — the model
    // never sees a placeholder, same reader law as the TUI's submit arm.
    const sent = expandPasteChips(text, textChips);
    // WEB-5a-i: the ring records what was sent, newest first (a failed
    // delivery keeps its prompt too, as in a shell — the prompt happened).
    history.value = pushPromptHistory(history.value, sent, activeSessionId.value);
    historyIndex = -1;
    emit(
        "send",
        sent,
        props.busy ? delivery.value : initialDelivery(),
        [...images.value],
        [...documents.value],
    );
}

/**
 * C-WEB-4.a: Ctrl+G opens the history search over the same ring Ctrl+↑/↓
 * walks, seeded with the draft so Escape can put it back — the TUI rule that
 * the draft the user is typing is not fuel for the search and never moves
 * while it is up. With nothing to search the chord is not consumed, exactly
 * as `Chat::buildHistorySearch()` answers null.
 */
const searchOpen = ref(false);
let searchSeed = "";

function openHistorySearch(): void {
    if (history.value.length === 0) return;
    searchSeed = props.modelValue;
    searchOpen.value = true;
}

function onHistoryAccept(entry: string): void {
    searchOpen.value = false;
    historyIndex = -1;
    emit("update:modelValue", entry);
    input.value?.focus();
}

function onHistoryClose(): void {
    searchOpen.value = false;
    // Restore the seed verbatim (the overlay never wrote the draft, so this
    // is the TUI's Escape arm applied — the draft is the user's again).
    emit("update:modelValue", searchSeed);
    input.value?.focus();
}

/** Ctrl+Up walks older, Ctrl+Down walks newer and lands back on the draft. */
function recallHistory(older: boolean): boolean {
    if (history.value.length === 0) return false;
    if (!older && historyIndex === -1) return false;
    if (historyIndex === -1) draftBackup = props.modelValue;
    const next = older
        ? Math.min(historyIndex + 1, history.value.length - 1)
        : historyIndex - 1;
    if (next === historyIndex) return true; // already at the oldest end: consume the key, change nothing
    historyIndex = next;
    emit(
        "update:modelValue",
        historyIndex === -1 ? draftBackup : (history.value[historyIndex] ?? ""),
    );
    return true;
}

/** Typing after a recall drops the recall position; the draft is live again. */
function onInput(event: Event): void {
    historyIndex = -1;
    emit("update:modelValue", (event.target as HTMLTextAreaElement).value);
}

/**
 * C-TUI-6.k: Web Speech dictation. The mic appears only where an engine is
 * available; on the browser engine the vendor's speech service hears the
 * audio and it never reaches the candy-code server (the title says so).
 * C-TUI-6.n: when the server advertises `transcribe` AND this browser can
 * record a declared mime, the mic instead rides the SERVER engine —
 * lib/recorder.ts captures the take and the audio pair transcribes it on
 * the user's own configured voice endpoint. Whichever engine answers, a
 * settled utterance is inserted at the caret — dictation never sends on
 * its own — and a lone Esc stops it, like the TUI's key.
 */
/**
 * The connection store read lazily and fail-soft: a page with no installed
 * Pinia (a standalone component test) has no server to advertise anything,
 * so the honest answer is "no transcription door" — the same shape as a
 * fresh app before the hello. Once installed, the singleton is memoised.
 */
type ConnectionStore = ReturnType<typeof useConnectionStore>
let connStore: ConnectionStore | null = null
function connection(): ConnectionStore | null {
    if (connStore === null) {
        try {
            connStore = useConnectionStore();
        } catch {
            return null;
        }
    }
    return connStore;
}
/** Set when a platform refuses an engine at start-up; the choice then degrades honestly. */
const recorderDead = ref(false);
const browserDead = ref(false);
const engine = computed<DictationEngine>(() =>
    pickEngine({
        canTranscribe: connection()?.canTranscribe === true,
        recorderReady: !recorderDead.value && recorderSupported(window),
        browserSpeech: !browserDead.value && dictationSupported(window),
    }),
);
const canDictate = computed(() => engine.value !== "none");
/** The take's own seconds budget; the server independently enforces its transport cap. */
const VOICE_MAX_SECONDS = 120;
/** '' between takes; 'recording' while the mic is open; 'transcribing' in flight server-side. */
const voiceState = ref<"" | "recording" | "transcribing">("");
const listening = ref(false);
const interim = ref("");
const dictationNotice = ref("");
let dictation: Dictation | null = null;
let take: ActiveTake | null = null;
/** Bumped by Esc/unmount so an in-flight server answer lands nowhere. */
let transcribeToken = 0;

/** The final text lands between the caret's ends; the parent owns the draft. */
function insertDictated(text: string): void {
    const value = props.modelValue;
    const el = input.value;
    if (el === null) {
        emit("update:modelValue", value + text);
        return;
    }
    const start = el.selectionStart ?? value.length;
    const end = el.selectionEnd ?? value.length;
    emit("update:modelValue", value.slice(0, start) + text + value.slice(end));
}

function stopDictation(): void {
    listening.value = false;
    interim.value = "";
    dictation?.stop();
}

/** Stop whichever engine is mid-flight; an in-flight upload is abandoned by token. */
function stopVoice(): void {
    if (voiceState.value === "recording") {
        take?.cancel();
        take = null;
        voiceState.value = "";
        listening.value = false;
        return;
    }
    if (voiceState.value === "transcribing") {
        transcribeToken++;
        voiceState.value = "";
        listening.value = false;
        return;
    }
    stopDictation();
}

function voiceFailureText(cause: unknown): string {
    if (cause instanceof RecorderError) {
        switch (cause.code) {
            case "permission-denied":
                return t("web.composer.voice.denied");
            case "no-device":
                return t("web.composer.voice.no_device");
            case "no-supported-mime":
                return t("web.composer.voice.no_mime");
            case "not-secure":
                return t("web.composer.voice.not_secure");
            default:
                return t("web.composer.voice.failed");
        }
    }
    return t("web.composer.voice.failed");
}

/** Upload a finished take and carry its transcription back to the caret. */
async function sendTake(finished: Take): Promise<void> {
    const token = ++transcribeToken;
    voiceState.value = "transcribing";
    listening.value = true;
    const finish = (notice: string, text?: string): void => {
        if (token !== transcribeToken) return;
        voiceState.value = "";
        listening.value = false;
        dictationNotice.value = notice;
        if (text !== undefined && text !== "") insertDictated(text);
    };
    try {
        const store = connection()
        if (store === null) {
            finish(t("web.composer.voice.failed"));
            return;
        }
        const audioBase64 = await encodeTakeBase64(finished.blob);
        if (token !== transcribeToken) return;
        const submitted = await store.request("audio.transcribe", {
            sessionId: activeSessionId.value,
            audioBase64,
            mime: finished.mime,
            language: navigator.language,
        });
        // The poll reads the job's own ledger; the bound is the composer's
        // patience, not a kill switch (E646): a still-running job simply
        // stops being watched here, and the server settles its own ledger.
        for (let polls = 0; polls < 240; polls++) {
            await new Promise((resolve) => setTimeout(resolve, 500));
            if (token !== transcribeToken) return;
            const status = await store.request("audio.status", {
                sessionId: activeSessionId.value,
                jobId: submitted.jobId,
            });
            if (status.state === "done") {
                finish("", status.text ?? "");
                return;
            }
            if (status.state === "failed") {
                finish(t("web.composer.voice.failed"));
                return;
            }
        }
        finish(t("web.composer.voice.failed"));
    } catch (cause) {
        finish(voiceFailureText(cause));
    }
}

async function toggleServerTake(): Promise<void> {
    if (voiceState.value === "recording") {
        const active = take;
        take = null;
        if (active === null) return;
        voiceState.value = "";
        listening.value = false;
        try {
            const finished = await active.stop();
            await sendTake(finished);
        } catch (cause) {
            dictationNotice.value = voiceFailureText(cause);
        }
        return;
    }
    if (voiceState.value !== "") return; // transcribing: the button waits its turn
    dictationNotice.value = "";
    interim.value = "";
    if (activeSessionId.value === "") {
        dictationNotice.value = t("web.composer.voice.no_session");
        return;
    }
    try {
        // Explicit window: the component and its tests share this one object.
        take = await startTake(window, VOICE_MAX_SECONDS, (finished) => {
            // The seconds cap fired: the encoder stopped itself; deliver the
            // take to its transcription like a user click would have.
            take = null;
            void sendTake(finished);
        });
    } catch (cause) {
        if (cause instanceof RecorderError && cause.code === "no-supported-mime") {
            // The server offers it, this browser cannot encode it: fall to
            // the browser engine for the rest of the page, visibly.
            recorderDead.value = true;
        }
        dictationNotice.value = voiceFailureText(cause);
        return;
    }
    voiceState.value = "recording";
    listening.value = true;
}

async function toggleDictation(): Promise<void> {
    if (engine.value === "server") {
        await toggleServerTake();
        return;
    }
    if (listening.value) {
        stopDictation();
        return;
    }
    dictationNotice.value = "";
    interim.value = "";
    // Explicit window: the component and its tests share this one object.
    dictation = createDictation(
        {
            lang: navigator.language,
            onInterim: (text) => {
                interim.value = text;
            },
            onFinal: (text) => {
                interim.value = "";
                insertDictated(text);
            },
            onError: (code) => {
                dictationNotice.value = dictationNoticeFor(code);
                if (code === "already-running") {
                    // The session died before it ever ran; the mic must not
                    // stay lit while the notice says it is already running.
                    listening.value = false;
                }
            },
            onEnd: () => {
                listening.value = false;
                interim.value = "";
            },
        },
        window,
    );
    if (dictation === null) {
        // Detection said yes, the platform said no: drop the button.
        browserDead.value = true;
        return;
    }
    listening.value = true;
    dictation.start();
}

onBeforeUnmount(() => {
    dictation?.stop();
    take?.cancel();
    transcribeToken++;
});

function onKeydown(event: KeyboardEvent): void {
    if (event.key === "Escape" && listening.value) {
        // While a take or dictation runs, a lone Esc is its stop key (C-TUI-6.k, C-TUI-6.n).
        event.preventDefault();
        stopVoice();
        return;
    }
    if (
        event.ctrlKey &&
        !event.metaKey &&
        !searchOpen.value &&
        history.value.length > 0 &&
        event.key.toLowerCase() === "g"
    ) {
        // C-WEB-4.a: the Ctrl+G search chord (browsers reserve Ctrl+R, so
        // this surface lands on the TUI's Ctrl+G); while the overlay is up
        // it owns the keyboard itself.
        event.preventDefault();
        openHistorySearch();
        return;
    }
    if (
        event.ctrlKey &&
        !event.metaKey &&
        suggestions.value.length === 0 &&
        (event.key === "ArrowUp" || event.key === "ArrowDown") &&
        recallHistory(event.key === "ArrowUp")
    ) {
        event.preventDefault();
        return;
    }
    const commands = suggestions.value.length;
    const agentRows = agentMentions.value.length;
    const mcpRows = mcpMentions.value.length;
    const popup =
        commands > 0
            ? commands
            : agentRows > 0
              ? agentRows
              : mcpRows > 0
                ? mcpRows
                : files.value.length;
    if (
        popup > 0 &&
        !event.ctrlKey &&
        !event.metaKey &&
        (event.key === "ArrowDown" || event.key === "ArrowUp")
    ) {
        event.preventDefault();
        selected.value =
            (selected.value + (event.key === "ArrowDown" ? 1 : popup - 1)) %
            popup;
        return;
    }
    if (popup > 0 && event.key === "Tab") {
        event.preventDefault();
        if (commands > 0) {
            const pick = suggestions.value[selected.value];
            if (pick) complete(pick);
        } else if (agentRows > 0) {
            const pick = agentMentions.value[selected.value];
            if (pick) completeAgent(pick);
        } else if (mcpRows > 0) {
            const pick = mcpMentions.value[selected.value];
            if (pick) completeMcp(pick);
        } else {
            const pick = files.value[selected.value];
            if (pick) completeFile(pick);
        }
        return;
    }
    if (
        popup === 0 &&
        !event.ctrlKey &&
        !event.metaKey &&
        !event.altKey &&
        props.modelValue === "" &&
        suggestion.value !== null &&
        (event.key === "ArrowRight" || event.key === "Tab")
    ) {
        // C-CTX-2.d: an empty draft and a ghost offer — → (or Tab, the TUI's
        // accept chord) fills the draft and retires the offer exactly once.
        // Read the offer before retiring it: the store is reactive, and a
        // clear-then-read would emit null.
        event.preventDefault();
        const offer = suggestion.value;
        if (activeSessionId.value !== "")
            useSessionStore(activeSessionId.value).state.suggestedPrompt = null;
        emit("update:modelValue", offer);
        return;
    }
    if (event.key === "Enter" && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        // A half-typed `/name` takes the highlighted row, as in the terminal;
        // the second Enter sends it. A name typed in full is sent at once.
        const command = suggestions.value[selected.value];
        if (command !== undefined && !answersTo(command, props.modelValue.slice(1))) {
            complete(command);
            return;
        }
        if (
            commands === 0 &&
            (agentRows > 0 || mcpRows > 0 || files.value.length > 0)
        ) {
            // Accept the highlighted row: a half-typed `@partial` — file,
            // `mcp:` or `agent:` — is never a sendable prompt.
            const agent =
                agentRows > 0 ? agentMentions.value[selected.value] : undefined;
            if (agent !== undefined) {
                completeAgent(agent);
                return;
            }
            const pick =
                mcpRows > 0
                    ? mcpMentions.value[selected.value]
                    : undefined;
            if (pick !== undefined) {
                completeMcp(pick);
                return;
            }
            const file = files.value[selected.value];
            if (file) completeFile(file);
            return;
        }
        submit();
        return;
    }
    if (event.key === "Escape") {
        if (quickAdd.value !== null) {
            // C-CTX-3.c: the offer answers Escape first — the draft never
            // left the textarea, so retiring the chip is the restore.
            event.preventDefault();
            cancelQuickAdd();
            return;
        }
        // Esc Esc stops the running turn; with none running and nothing
        // typed it offers the earlier prompts, as in the TUI.
        const now = Date.now();
        if (now - lastEscape < 600 && (props.busy || props.modelValue === "")) {
            lastEscape = 0;
            if (props.busy) emit("stop");
            else emit("rewind");
        } else {
            lastEscape = now;
        }
    }
}

/**
 * C-CTX-3.c: the web twin of the TUI's `#` quick-add. A single-line draft
 * starting with `#` (not `##`, not bare) raises a confirm chip instead of a
 * turn — confirming appends `- text\n` to the personal file through the
 * served `context.instructionWrite`, the same write the Context panel's Edit
 * uses, so the note reaches the model as an instruction, never as prompt
 * text. Escape or Cancel retires the chip and the draft is untouched (it
 * never left the textarea — the TUI's Escape-restore in web shape); a send
 * with an edited draft re-evaluates the shape. While a turn runs the offer
 * is never raised, and attachments never ride one: busy text belongs to the
 * queue and a note is prose, exactly as in the TUI.
 */
const quickAdd = ref<{ line: string } | null>(null);
const quickAddBusy = ref(false);
const quickAddError = ref<string | null>(null);

function quickAddLine(value: string): string | null {
    const text = value.trim();
    if (!text.startsWith("#") || text.startsWith("##") || /[\r\n\v\f\u0085\u2028\u2029]/.test(text)) return null;
    const body = text.slice(1).trim();
    if (body === "") return null;
    return `- ${body}\n`;
}

/** Returns true when the send was consumed as (or answered by) the offer. */
function answerQuickAdd(): boolean {
    if (quickAddBusy.value) return true;
    if (quickAdd.value !== null) {
        // Round-1 fix (MINOR-3): an offer is answered from the DRAFT, not
        // from the moment the chip was raised. Re-derive the line against the
        // current modelValue so an edited draft appends the EDITED line —
        // the stale offer used to win and then clear the edit. A draft the
        // `#` shape no longer describes retires the chip and the Enter goes
        // through as a plain send, exactly as the block doc above promises.
        const fresh = quickAddLine(props.modelValue);
        if (fresh === null) {
            cancelQuickAdd();
            return false;
        }
        quickAdd.value = { line: fresh };
        void confirmQuickAdd();
        return true;
    }
    if (props.busy || activeSessionId.value === "") return false;
    if (images.value.length > 0 || documents.value.length > 0) return false;
    const line = quickAddLine(props.modelValue);
    if (line === null) return false;
    quickAdd.value = { line };
    quickAddError.value = null;
    return true;
}

async function confirmQuickAdd(): Promise<void> {
    const offer = quickAdd.value;
    if (offer === null || quickAddBusy.value || activeSessionId.value === "") return;
    quickAddBusy.value = true;
    quickAddError.value = null;
    try {
        await useConnectionStore().request("context.instructionWrite", {
            sessionId: activeSessionId.value,
            path: "personal",
            append: offer.line,
        });
        quickAdd.value = null;
        emit("update:modelValue", "");
    } catch (failure) {
        quickAddError.value = failure instanceof Error ? failure.message : String(failure);
    } finally {
        quickAddBusy.value = false;
    }
}

function cancelQuickAdd(): void {
    quickAdd.value = null;
    quickAddError.value = null;
}

defineExpose({ focus: () => input.value?.focus(), accepted });
</script>

<template>
    <div
        class="composer"
        data-testid="composer-root"
        @dragover.prevent
        @drop="onDrop"
    >
        <ul
            v-if="suggestions.length > 0"
            ref="suggestList"
            class="suggest"
            role="listbox"
            data-testid="command-suggestions"
            id="composer-list-commands"
        >
            <li
                v-for="(command, i) in suggestions"
                :key="command.name"
                :id="`composer-opt-${i}`"
                role="option"
                :aria-selected="i === selected"
                :class="{ on: i === selected }"
                @mousedown.prevent="complete(command)"
            >
                <span class="cmd">/{{ command.name.replace(/^\//, "") }}</span>
                <span v-if="command.argumentHint" class="hint">{{
                    command.argumentHint
                }}</span>
                <span class="desc">{{ command.description }}</span>
            </li>
        </ul>
        <ul
            v-if="suggestions.length === 0 && mcpMentions.length > 0"
            class="suggest"
            role="listbox"
            data-testid="mcp-suggestions"
            id="composer-list-mcp"
        >
            <li
                v-for="(mention, i) in mcpMentions"
                :key="`${mention.server}:${mention.uri}`"
                :id="`composer-opt-${i}`"
                role="option"
                :aria-selected="i === selected"
                :class="{ on: i === selected }"
                @mousedown.prevent="completeMcp(mention)"
            >
                <span class="cmd">{{ `mcp:${mention.server}:${mention.uri}` }}</span>
                <span v-if="mention.name" class="desc">{{ mention.name }}</span>
            </li>
        </ul>
        <ul
            v-if="suggestions.length === 0 && agentMentions.length > 0"
            class="suggest"
            role="listbox"
            data-testid="agent-suggestions"
            id="composer-list-agents"
        >
            <li
                v-for="(name, i) in agentMentions"
                :key="name"
                :id="`composer-opt-${i}`"
                role="option"
                :aria-selected="i === selected"
                :class="{ on: i === selected }"
                @mousedown.prevent="completeAgent(name)"
            >
                <span class="cmd">{{ `agent:${name}` }}</span>
                <span class="desc">{{ t("web.composer.agent_delegate") }}</span>
            </li>
        </ul>
        <ul
            v-if="suggestions.length === 0 && files.length > 0"
            class="suggest"
            role="listbox"
            data-testid="file-suggestions"
            id="composer-list-files"
        >
            <li
                v-for="(file, i) in files"
                :key="file"
                :id="`composer-opt-${i}`"
                role="option"
                :aria-selected="i === selected"
                :class="{ on: i === selected }"
                @mousedown.prevent="completeFile(file)"
            >
                <span class="cmd">{{ file }}</span>
            </li>
        </ul>
        <div class="entry">
            <div
                v-if="images.length > 0"
                class="chips"
                data-testid="paste-chips"
            >
                <figure
                    v-for="(image, i) in images"
                    :key="`${image.name}-${i}`"
                    class="chip"
                >
                    <img
                        :src="`data:${image.mime};base64,${image.data}`"
                        :alt="image.name"
                    />
                    <button
                        type="button"
                        class="remove"
                        :aria-label="t('web.composer.remove_chip_aria', { name: image.name })"
                        data-testid="paste-chip-remove"
                        @click="images.splice(i, 1)"
                    >
                        ×
                    </button>
                </figure>
            </div>
            <div
                v-if="documents.length > 0"
                class="chips"
                data-testid="document-chips"
            >
                <span
                    v-for="(doc, i) in documents"
                    :key="`${doc.name}-${i}`"
                    class="chip doc-chip"
                >
                    <span class="doc-name" :title="doc.name">{{ doc.name }}</span>
                    <button
                        type="button"
                        class="remove"
                        :aria-label="t('web.composer.remove_chip_aria', { name: doc.name })"
                        data-testid="document-chip-remove"
                        @click="documents.splice(i, 1)"
                    >
                        ×
                    </button>
                </span>
            </div>
            <textarea
                ref="input"
                :value="modelValue"
                rows="3"
                :disabled="disabled"
                role="combobox"
                aria-autocomplete="list"
                aria-haspopup="listbox"
                :aria-controls="activeListId"
                :aria-expanded="
                    suggestions.length > 0 ||
                    mcpMentions.length > 0 ||
                    agentMentions.length > 0 ||
                    files.length > 0
                "
                :aria-activedescendant="
                    suggestions.length > 0 ||
                    mcpMentions.length > 0 ||
                    agentMentions.length > 0 ||
                    files.length > 0
                        ? `composer-opt-${selected}`
                        : undefined
                "
                :placeholder="
                    busy
                        ? t('web.composer.placeholder_busy')
                        : (suggestion ??
                            t('web.composer.placeholder_default'))
                "
                :aria-label="t('web.composer.message_aria')"
                data-testid="composer-input"
                @input="onInput"
                @keydown="onKeydown"
                @paste="onPaste"
            />
            <!-- UXB-F8: while an offer is live the textarea swallows Tab and → to
                 accept it, and the placeholder was the only signal — placeholder
                 text is announced inconsistently across screen readers. A polite
                 status region speaks the server-served offer the moment it
                 arrives. No new prose: the content is the offer itself. -->
            <div
                v-if="suggestion !== null"
                class="sr-only"
                role="status"
                aria-live="polite"
                data-testid="composer-suggestion-announcement"
            >
                {{ suggestion }}
            </div>
            <div v-if="interim !== ''" class="dictation-hint" data-testid="composer-dictation-hint">
                {{ interim }}
            </div>
            <!-- UXB-F10 (n56): a live region inserted WITH content announces
                 inconsistently across screen readers. The announced copy lives
                 in these always-mounted sr-only twins (the house pattern of
                 the question/reply announcements); the visible chips stay
                 conditional and carry no live role themselves. -->
            <p class="sr-only" role="status" aria-live="polite" data-testid="composer-announce-hint">{{ interim }}</p>
            <div v-if="dictationNotice !== ''" class="dictation-notice" data-testid="composer-dictation-notice">
                {{ dictationNotice }}
            </div>
            <p class="sr-only" role="status" aria-live="polite" data-testid="composer-announce-notice">
                {{ dictationNotice }}
            </p>
            <div v-if="voiceState === 'transcribing'" class="dictation-hint" data-testid="composer-voice-transcribing">
                {{ t("web.composer.voice.transcribing") }}
            </div>
            <p class="sr-only" role="status" aria-live="polite" data-testid="composer-announce-voice">
                {{ voiceState === "transcribing" ? t("web.composer.voice.transcribing") : "" }}
            </p>
            <div v-if="quickAdd !== null" class="quick-add" data-testid="composer-quick-add">
                <span class="quick-add-note"
                    >{{ t("web.composer.quick_add_note", { line: quickAdd.line.trim() }) }}</span
                >
                <button
                    type="button"
                    data-testid="composer-quick-add-confirm"
                    :disabled="quickAddBusy"
                    @click="confirmQuickAdd"
                >
                    {{ t("web.composer.quick_add") }}
                </button>
                <button
                    type="button"
                    data-testid="composer-quick-add-cancel"
                    @click="cancelQuickAdd"
                >
                    {{ t("web.composer.quick_add_cancel") }}
                </button>
                <span
                    v-if="quickAddError"
                    class="quick-add-error"
                    role="alert"
                    data-testid="composer-quick-add-error"
                    >{{ quickAddError }}</span
                >
            </div>
            <p class="sr-only" role="status" aria-live="polite" data-testid="composer-announce-quick-add">
                {{ quickAdd ? t("web.composer.quick_add_note", { line: quickAdd.line.trim() }) : "" }}
            </p>
            <!-- Beside the box, not in the button column: the labels are long and
                 would squeeze the text on a phone. -->
            <div v-if="busy" class="stop-more">
                <button
                    type="button"
                    data-testid="composer-stop-step"
                    :title="t('web.composer.stop_after_step_title')"
                    :disabled="stopping"
                    @click="emit('stop', 'soft')"
                >
                    {{ t("web.composer.stop_after_step") }}
                </button>
                <button
                    v-if="(queued ?? 0) > 0"
                    type="button"
                    data-testid="composer-stop-clear"
                    :title="t('web.composer.stop_clear_queue_title')"
                    @click="emit('stop', 'hard', true)"
                >
                    {{ t("web.composer.stop_clear_queue") }}
                </button>
            </div>
        </div>
        <div class="controls">
            <button
                type="button"
                class="attach"
                :aria-label="t('web.composer.attach_aria')"
                :title="t('web.composer.attach_title')"
                data-testid="composer-attach"
                @click="pickFiles"
            >
                {{ t("web.composer.attach") }}
            </button>
            <input
                ref="fileInput"
                type="file"
                multiple
                accept="application/pdf,image/*"
                tabindex="-1"
                data-testid="composer-file-input"
                class="file-input"
                @change="onFilesPicked"
            />
            <button
                v-if="canDictate"
                type="button"
                class="mic"
                :class="{ live: listening }"
                :aria-pressed="listening"
                :aria-label="listening ? t('web.composer.mic_aria_stop') : t('web.composer.mic_aria')"
                :title="engine === 'server' ? t('web.composer.voice.title') : t('web.composer.mic_title')"
                data-testid="composer-mic"
                @click="toggleDictation"
            >
                {{ listening ? t("web.composer.mic_live") : t("web.composer.mic") }}
            </button>
            <select
                v-if="busy"
                v-model="delivery"
                :aria-label="t('web.composer.delivery_aria')"
                data-testid="composer-delivery"
            >
                <option value="queue">{{ t("web.composer.send_delivery_queue") }}</option>
                <option value="steer">{{ t("web.composer.send_delivery_steer") }}</option>
                <option value="interrupt">{{ t("web.composer.send_delivery_interrupt") }}</option>
            </select>
            <button
                type="button"
                class="primary"
                :disabled="
                    disabled || waiting || modelValue.trim() === '' || blockedReason !== ''
                "
                :title="blockedReason"
                :aria-describedby="blockedReason !== '' ? 'composer-send-blocked' : undefined"
                data-testid="composer-send"
                @click="submit"
            >
                {{
                    busy
                        ? delivery === "queue"
                            ? t("web.composer.send_delivery_queue")
                            : delivery === "steer"
                              ? t("web.composer.send_delivery_steer")
                              : t("web.composer.send_delivery_interrupt")
                        : t("web.composer.send")
                }}
            </button>
            <p
                v-if="blockedReason !== ''"
                id="composer-send-blocked"
                class="sr-only"
                role="status"
                aria-live="polite"
                data-testid="composer-send-blocked"
            >
                {{ blockedReason }}
            </p>
            <button
                v-if="busy"
                type="button"
                class="danger"
                data-testid="composer-stop"
                :title="t('web.composer.stop_title')"
                @click="emit('stop')"
            >
                {{ t("web.composer.stop") }}
            </button>
        </div>
        <HistorySearch
            v-if="searchOpen"
            :entries="history"
            @accept="onHistoryAccept"
            @close="onHistoryClose"
        />
    </div>
</template>

<style scoped>
.composer {
    position: relative;
    display: flex;
    gap: 0.5rem;
    align-items: flex-end;
}
.entry {
    flex: 1;
    min-width: 0;
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}
textarea {
    width: 100%;
    min-width: 0;
    resize: vertical;
    min-height: 3.2rem;
    max-height: 40vh;
    padding: 0.5rem 0.6rem;
    font: inherit;
    color: var(--text);
    background: var(--panel);
    border: 1px solid var(--line);
    border-radius: 6px;
}
textarea:focus {
    outline: 2px solid var(--accent);
    outline-offset: -1px;
}
.stop-more {
    display: flex;
    flex-wrap: wrap;
    gap: 0.35rem;
    font-size: 0.8125rem;
}
.controls {
    display: flex;
    flex-direction: column;
    gap: 0.35rem;
}
.chips {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
}
.chip {
    position: relative;
    margin: 0;
}
.chip img {
    display: block;
    width: 3.2rem;
    height: 3.2rem;
    object-fit: cover;
    border: 1px solid var(--line);
    border-radius: 6px;
}
.chip .remove {
    position: absolute;
    top: -0.4rem;
    right: -0.4rem;
    width: 1.15rem;
    height: 1.15rem;
    padding: 0;
    line-height: 1;
    border-radius: 50%;
    border: 1px solid var(--line);
    background: var(--panel);
    color: var(--text);
    cursor: pointer;
}
/* C-WEB-4.e: the document chip is the same corner-close machine, a name
   instead of a thumbnail. */
.doc-chip {
    display: flex;
    gap: 0.4rem;
    align-items: center;
    max-width: 100%;
    padding: 0.25rem 0.6rem;
}
.doc-name {
    max-width: 14rem;
    overflow: hidden;
    font-family: var(--mono);
    white-space: nowrap;
    text-overflow: ellipsis;
}
.file-input {
    display: none;
}
.suggest {
    position: absolute;
    left: 0;
    bottom: 100%;
    margin: 0 0 0.25rem;
    padding: 0.25rem 0;
    list-style: none;
    background: var(--panel);
    border: 1px solid var(--line);
    border-radius: 6px;
    max-width: 100%;
    max-height: 16rem;
    overflow-y: auto;
    z-index: 5;
}
.suggest li {
    display: flex;
    gap: 0.6rem;
    padding: 0.25rem 0.6rem;
    cursor: pointer;
    white-space: nowrap;
    overflow: hidden;
}
.suggest li.on {
    background: var(--line);
}
.cmd {
    font-family: var(--mono);
}
.hint,
.desc {
    color: var(--muted);
    overflow: hidden;
    text-overflow: ellipsis;
}
.mic.live {
    border-color: var(--error);
    color: var(--error);
}
.dictation-hint {
    color: var(--muted);
    font-style: italic;
    overflow-wrap: anywhere;
}
.dictation-notice {
    color: var(--error);
}
.quick-add {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
    align-items: baseline;
    border: 1px solid var(--accent);
    border-radius: 6px;
    padding: 0.3rem 0.5rem;
}
.quick-add-note {
    flex: 1 1 auto;
    overflow-wrap: anywhere;
}
.quick-add-error {
    color: var(--error);
}
@media (max-width: 600px) {
    /* UX-12: narrow */
    .composer {
        flex-direction: column;
        align-items: stretch;
    }
    .controls {
        flex-direction: row;
        justify-content: flex-end;
    }
}
</style>
