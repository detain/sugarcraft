<script setup lang="ts">
import { ref, watch } from 'vue'
import { t } from '../lib/i18n'
import { useDialog } from '../lib/useDialog'
import { useConnectionStore } from '../stores/connection'
import LoginView from '../views/LoginView.vue'

/**
 * Asked for when the server lets this page in no longer although nobody signed
 * out. The page behind it stays as it was, hidden: leaving it for the sign-in
 * page would tear down whatever holds text that was not sent.
 */
const connection = useConnectionStore()
const panel = ref<HTMLElement | null>(null)
const dialog = useDialog({ panel, open: () => connection.signInAgain, handleEscape: false })

// The keyboard goes back to where it was, which can be focused only once the
// page is shown again: after the update, later than the dialog's own way back.
let left: Element | null = null
watch(() => connection.signInAgain, (on) => { if (on) left = document.activeElement }, { flush: 'sync', immediate: true })
watch(() => connection.signInAgain, (on) => {
  if (on) return
  if (left instanceof HTMLElement && left.isConnected) left.focus()
  left = null
}, { flush: 'post' })
</script>

<template>
  <div
    v-if="connection.signInAgain"
    ref="panel"
    role="dialog"
    aria-modal="true"
    aria-labelledby="sign-in-title"
    aria-describedby="sign-in-again-text"
    tabindex="-1"
    class="again"
    data-testid="sign-in-again"
    @keydown="dialog.onKeydown"
  >
    <LoginView again />
    <button type="button" class="link" data-testid="sign-in-forget" @click="connection.forget()">{{ t('web.views.login.again_forget') }}</button>
  </div>
</template>

<style scoped>
.again {
  flex: 1;
  min-height: 0;
  overflow-y: auto;
}
.again > button {
  display: block;
  max-width: 32rem;
  margin: -2rem auto 1rem;
}
</style>
