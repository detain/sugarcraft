import { defineStore } from 'pinia'
import { ref } from 'vue'
import { useConnectionStore } from '../connection'

/** The setting, its default and its limit, as the terminal's list of agents follows it. */
const KEY = 'agentListLingerSeconds'
const DEFAULT_SECONDS = 10
const MAX_SECONDS = 3600

/**
 * How long a finished run stays in the list of running ones: the setting the
 * terminal follows, asked for once per connection when the first list needs it.
 */
export const useLingerStore = defineStore('agentLinger', () => {
  const connection = useConnectionStore()
  const seconds = ref(DEFAULT_SECONDS)
  let asked = false

  async function need(): Promise<void> {
    if (asked) return
    asked = true
    try {
      const { values } = await connection.request('settings.get', { scope: 'effective' })
      const value = (values[KEY] as { value?: unknown } | undefined)?.value
      if (typeof value === 'number') seconds.value = Math.max(0, Math.min(value, MAX_SECONDS))
    } catch {
      // The default is as good a guess as any; the next connection asks again.
    }
  }

  connection.onHello(() => {
    asked = false
  })

  return { seconds, need }
})
