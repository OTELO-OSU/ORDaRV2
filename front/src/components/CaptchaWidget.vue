<!--
  Wraps the self-hosted, open-source ALTCHA proof-of-work widget (no third-party
  service, no tracking) and emits the solved payload via v-model, or null while
  unsolved/expired/errored.
-->
<template>
  <div class="d-flex align-center justify-center">
    <altcha-widget
      ref="widget"
      :challenge="challengeUrl"
      hidefooter
    ></altcha-widget>
  </div>
</template>

<script>
import { API_HOST } from '@/utils/final'

export default {
  name: 'CaptchaWidget',
  emits: ['update:modelValue'],
  data() {
    return { challengeUrl: `${API_HOST}/api/captcha/challenge` }
  },
  mounted() {
    this.$refs.widget.addEventListener('statechange', this.onStateChange)
  },
  beforeUnmount() {
    this.$refs.widget?.removeEventListener('statechange', this.onStateChange)
  },
  methods: {
    onStateChange(event) {
      const verified = event.detail?.state === 'verified'
      this.$emit('update:modelValue', verified ? event.detail.payload : null)
    },
    reset() {
      this.$refs.widget?.reset?.()
    },
  },
}
</script>
