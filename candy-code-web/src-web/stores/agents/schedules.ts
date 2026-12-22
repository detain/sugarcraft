import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { BackgroundSession, MethodParams, Schedule } from '../../protocol/generated'
import { useConnectionStore } from '../connection'
import { describe } from '../session'

export type ScheduleAction = MethodParams<'schedules.set'>['action']
export type NewSchedule = Pick<MethodParams<'schedules.set'>, 'name' | 'interval' | 'prompt' | 'heartbeat'>

/** The tag the server puts on every background run a schedule started. */
const RUN_TAG = 'schedule'

/**
 * The repeating prompts of the project on screen (`schedules.*`): the rows of
 * schedules.json bound to it and the loops of the session shown. Read when
 * that session changes and whenever a schedule's run starts or ends, which is
 * what moves a row's next time and its last outcome.
 */
export const useSchedulesStore = defineStore('schedules', () => {
  const connection = useConnectionStore()
  const items = ref<Schedule[]>([])
  /** Rows of other projects, which the server only counts. */
  const elsewhere = ref(0)
  /** Notes about broken rows, which the server only counts. */
  const problems = ref(0)
  const loading = ref(false)
  const error = ref<string | null>(null)
  const sessionId = ref<string | null>(null)
  /** Whether anything on screen shows the list; without it no event asks for it. */
  let shown = false
  // The newest question: a slow answer to an older one, or for the session left behind, is dropped.
  let asked = 0

  function named(): { sessionId?: string } {
    return sessionId.value === null ? {} : { sessionId: sessionId.value }
  }

  function take(answer: { items: Schedule[]; elsewhere: number; problems: number }): void {
    items.value = answer.items
    elsewhere.value = answer.elsewhere
    problems.value = answer.problems
    error.value = null
  }

  async function show(id: string | null): Promise<void> {
    shown = true
    if (id !== sessionId.value) {
      sessionId.value = id
      take({ items: [], elsewhere: 0, problems: 0 })
    }
    await load()
  }

  function hide(): void {
    shown = false
  }

  async function load(): Promise<void> {
    const mine = ++asked
    loading.value = true
    try {
      const answer = await connection.request('schedules.list', named())
      if (mine === asked) take(answer)
    } catch (failure) {
      if (mine === asked) error.value = describe(failure)
    } finally {
      if (mine === asked) loading.value = false
    }
  }

  /** Change a row; the answer is the list as it now stands. A refusal is thrown. */
  async function change(params: Omit<MethodParams<'schedules.set'>, 'sessionId'>): Promise<void> {
    const mine = ++asked
    try {
      const answer = await connection.request('schedules.set', { ...named(), ...params })
      if (mine === asked) take(answer)
    } finally {
      if (mine === asked) loading.value = false
    }
  }

  const set = (action: Exclude<ScheduleAction, 'add'>, name: string): Promise<void> => change({ action, name })
  const add = (schedule: NewSchedule): Promise<void> => change({ action: 'add', ...schedule })

  connection.onHello(() => {
    if (shown) void load()
  })

  connection.onEvent((envelope) => {
    if (!shown || (envelope.type !== 'bg.started' && envelope.type !== 'bg.completed')) return
    if ((envelope.data as unknown as BackgroundSession).tags?.includes(RUN_TAG)) void load()
  })

  return { items, elsewhere, problems, loading, error, show, hide, load, set, add }
})

/** A cadence the way `/schedules add` takes it: `1d`, `6h`, `15m`, `90s`. */
export function everyLabel(seconds: number): string {
  for (const [size, unit] of [[86_400, 'd'], [3600, 'h'], [60, 'm']] as const) {
    if (seconds % size === 0) return `${seconds / size}${unit}`
  }
  return `${seconds}s`
}
