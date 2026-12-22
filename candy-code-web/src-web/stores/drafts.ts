import { defineStore, getActivePinia } from 'pinia'
import { computed, reactive, ref, watch, type WritableComputedRef } from 'vue'
import { onKeyErased, onScopeChange } from './storage'

/**
 * Text somebody typed and has not sent or saved yet, wherever in the page that
 * was. A panel is torn down when its drawer closes, another tab is picked or
 * the agent view is left, and shows another session's things when the session
 * on screen changes; what was typed into it stays here meanwhile, under a name
 * that says what it is about.
 *
 * Kept in memory only: a note or an instruction can hold things that do not
 * belong in localStorage. So leaving the page asks first while there is any.
 * The composer's own drafts are not among them, they are stored
 * (`stores/layout.ts`). A sign-out forgets these as it does those. When
 * somebody else signs in on this page they are put away, out of sight, until
 * the one who typed them is back.
 */
export const useDraftsStore = defineStore('drafts', () => {
  const texts = reactive<Record<string, string>>({})
  /** What a text started from, when that was not nothing: the note being edited, the prompt just sent. */
  const origins = reactive<Record<string, string>>({})
  /** Editors that keep their text themselves and say when it is unsaved. */
  const held = reactive(new Set<string>())

  /** $key holds text that would be lost. */
  function changed(key: string): boolean {
    const text = texts[key]
    if (text === undefined) return false
    return origins[key] === undefined ? text.trim() !== '' : text !== origins[key]
  }

  const unsaved = computed(() => held.size > 0 || Object.keys(texts).some(changed))

  /** Always a string: a number field hands its value over as a number. */
  function put(key: string, text: string | number): void {
    texts[key] = String(text)
  }

  /** Edit something that is there: $key holds $text, and is unsaved once it differs. */
  function begin(key: string, text: string): void {
    origins[key] = text
    texts[key] = text
  }

  function drop(key: string): void {
    delete texts[key]
    delete origins[key]
  }

  /** $text of $key was sent or saved: forget it, but not what has been typed since. */
  function sent(key: string, text: string): void {
    if (texts[key] === text) drop(key)
    else if (origins[key] !== undefined) origins[key] = text
  }

  /** $text of $key was sent and stays in its field: unsaved again once it is changed. */
  function kept(key: string, text: string): void {
    if (texts[key] !== undefined) origins[key] = text
  }

  /** Forget everything whose name starts with $prefix. */
  function dropAll(prefix: string): void {
    for (const key of Object.keys(texts)) if (key.startsWith(prefix)) drop(key)
  }

  function hold(key: string, on: boolean): void {
    if (on) held.add(key)
    else held.delete(key)
  }

  function clear(): void {
    dropAll('')
    held.clear()
  }

  onKeyErased('drafts', clear)

  const putAway = new Map<string, { texts: Record<string, string>; origins: Record<string, string> }>()
  onScopeChange({
    leave: (scope) => { if (Object.keys(texts).length > 0) putAway.set(scope, { texts: { ...texts }, origins: { ...origins } }) },
    enter: (scope) => {
      const left = putAway.get(scope)
      putAway.delete(scope)
      Object.assign(texts, left?.texts)
      Object.assign(origins, left?.origins)
    },
  })

  function ask(event: BeforeUnloadEvent): void {
    event.preventDefault()
  }
  // Only while there is something to lose: a page with this listener is not
  // kept for the Back button by some browsers.
  watch(unsaved, (some) => {
    if (typeof window === 'undefined') return
    if (some) window.addEventListener('beforeunload', ask)
    else window.removeEventListener('beforeunload', ask)
  }, { flush: 'sync' })

  return { texts, unsaved, changed, put, begin, drop, dropAll, sent, kept, hold, clear }
})

/** The draft kept under the name $key gives now, for a `v-model`; $initial is what is shown before anything is typed. */
export function useDraft(key: () => string, initial: () => string = () => ''): WritableComputedRef<string> {
  // A component shown on its own, without the app's stores, keeps its own.
  if (getActivePinia() === undefined) {
    const own = ref('')
    return computed({ get: () => own.value, set: (text) => { own.value = text } })
  }
  const drafts = useDraftsStore()
  return computed({ get: () => drafts.texts[key()] ?? initial(), set: (text) => drafts.put(key(), text) })
}
