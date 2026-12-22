import { defineStore, getActivePinia } from 'pinia'
import { computed, reactive, ref, watch, type WritableComputedRef } from 'vue'
import { onKeyErased } from './storage'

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
 * (`stores/layout.ts`). A sign-out, and a sign-in, which may be somebody
 * else's, forget these as they do those.
 */
export const useDraftsStore = defineStore('drafts', () => {
  const texts = reactive<Record<string, string>>({})
  /** Editors that keep their text themselves and say when it is unsaved. */
  const held = reactive(new Set<string>())

  const unsaved = computed(() => held.size > 0 || Object.values(texts).some((text) => text.trim() !== ''))

  function put(key: string, text: string): void {
    if (text === '') delete texts[key]
    else texts[key] = text
  }

  /** $text of $key was sent: forget it, unless more has been typed since. */
  function sent(key: string, text: string): void {
    if (texts[key] === text) delete texts[key]
  }

  function hold(key: string, on: boolean): void {
    if (on) held.add(key)
    else held.delete(key)
  }

  function clear(): void {
    for (const key of Object.keys(texts)) delete texts[key]
    held.clear()
  }

  onKeyErased('drafts', clear)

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

  return { texts, unsaved, put, sent, hold, clear }
})

/** The draft kept under the name $key gives now, for a `v-model`. */
export function useDraft(key: () => string): WritableComputedRef<string> {
  // A component shown on its own, without the app's stores, keeps its own.
  if (getActivePinia() === undefined) {
    const own = ref('')
    return computed({ get: () => own.value, set: (text) => { own.value = text } })
  }
  const drafts = useDraftsStore()
  return computed({ get: () => drafts.texts[key()] ?? '', set: (text) => drafts.put(key(), text) })
}
