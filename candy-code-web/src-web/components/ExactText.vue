<script setup lang="ts">
import { computed, ref } from 'vue'
import { t } from '../lib/i18n'
import { cut, sizeOf } from '../lib/textCut'
import { visibleParts, type TextKind } from '../lib/visibleText'

/**
 * Text somebody is asked to agree to, exactly as it is: every space and line
 * break stands, every line wraps instead of running out of the box, a
 * character that is not seen or passes for another is written out, and what a
 * long text leaves out is named with its size beside the button that shows it.
 */
const props = withDefaults(defineProps<{ text: string; kind?: TextKind; inline?: boolean; mono?: boolean }>(), { kind: 'exact', inline: false, mono: false })

const all = ref(false)
const pieces = computed(() => cut(props.text))
const isCut = computed(() => !all.value && pieces.value.hidden !== '')
const head = computed(() => visibleParts(isCut.value ? pieces.value.head : props.text, props.kind))
const tail = computed(() => (isCut.value ? visibleParts(pieces.value.tail, props.kind) : []))
</script>

<template>
  <component :is="inline ? 'span' : 'div'" class="exact" :class="[kind, { inline, mono }]">
    <component :is="inline ? 'span' : 'pre'"><template v-for="(part, index) in head" :key="index"><mark v-if="part.spelled">{{ part.text }}</mark><template v-else>{{ part.text }}</template></template></component>
    <template v-if="isCut">
      <span class="hidden" data-testid="exact-hidden">{{ t('web.approvals.hidden', { size: sizeOf(pieces.hidden) }) }}
        <button type="button" class="link" data-testid="exact-show-all" @click="all = true">{{ t('web.approvals.show_all') }}</button>
      </span>
      <component :is="inline ? 'span' : 'pre'"><template v-for="(part, index) in tail" :key="index"><mark v-if="part.spelled">{{ part.text }}</mark><template v-else>{{ part.text }}</template></template></component>
    </template>
  </component>
</template>

<style scoped>
.exact {
  min-width: 0;
}
.exact > pre,
.exact.inline > span:not(.hidden) {
  margin: 0;
  font-family: var(--mono);
  font-size: 0.8125rem;
  white-space: break-spaces;
  overflow-wrap: anywhere;
  /* Left to right in the order of the bytes, whatever the letters: a mix of
     directions would move the separators of a command around. */
  direction: ltr;
  unicode-bidi: bidi-override;
}
.exact.prose > pre,
.exact.prose.inline > span:not(.hidden) {
  font-family: inherit;
  font-size: 0.875rem;
  direction: inherit;
  unicode-bidi: isolate;
}
.exact.mono > pre {
  font-family: var(--mono);
  font-size: 0.8125rem;
}
mark {
  background: none;
  color: var(--error);
  font-family: var(--mono);
  font-weight: 600;
}
.hidden {
  display: block;
  margin: 0.15rem 0;
  color: var(--warn);
  font-size: 0.8125rem;
}
</style>
