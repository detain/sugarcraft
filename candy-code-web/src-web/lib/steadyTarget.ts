import { onBeforeUnmount, onMounted, ref, type Ref } from 'vue'

/** How long a target must have been where it is before a click on it counts. */
export const STEADY_MS = 500
const SAMPLE_MS = 100

export interface SteadyTarget {
  steady: Readonly<Ref<boolean>>
  /** Whether a click was meant for what now stands under the pointer. */
  admits: (event: Event) => boolean
  /** To be called when the pointer goes down: a move since the last sample counts as one now. */
  sample: () => void
}

/**
 * A question comes up while its reader is doing something else, and pushes
 * down, or takes the place of, what they were about to click: the second half
 * of a double-click on one question then answers the next. So a click on
 * something that has only just appeared or moved is not taken.
 *
 * Only a pointer aims at a place. A press from the keyboard or an assistive
 * tool (`detail` 0) goes to the element that has the focus, and always counts.
 */
export function useSteadyTarget(element: Ref<HTMLElement | null>, now: () => number = () => performance.now()): SteadyTarget {
  const steady = ref(false)
  let place = ''
  let since = now()
  let timer: ReturnType<typeof setInterval> | null = null

  function sample(): void {
    const box = element.value?.getBoundingClientRect()
    const here = box === undefined ? '' : `${Math.round(box.left)},${Math.round(box.top)}`
    if (here !== place) {
      place = here
      since = now()
    }
    steady.value = now() - since >= STEADY_MS
  }

  function admits(event: Event): boolean {
    if (!(event instanceof MouseEvent) || event.detail === 0) return true
    sample()
    return steady.value
  }

  onMounted(() => {
    since = now()
    sample()
    timer = setInterval(sample, SAMPLE_MS)
  })
  onBeforeUnmount(() => {
    if (timer !== null) clearInterval(timer)
  })

  return { steady, admits, sample }
}
