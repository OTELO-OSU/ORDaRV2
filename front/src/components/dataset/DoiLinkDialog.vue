<template>
  <v-dialog :model-value="modelValue" max-width="400" @update:model-value="$emit('update:modelValue', $event)">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-sim-outline</v-icon>
        Dataset DOI link
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text class="text-subtitle-1 text-center">
        <v-icon class="ml-2" :class="{ copied }" style="cursor: pointer;" title="Copy DOI link to clipboard" @click="copy">
          {{ copied ? 'mdi-check' : 'mdi-content-copy' }}
        </v-icon>
        <a :href="url" target="_blank" rel="noopener noreferrer">{{ url }}</a>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="$emit('update:modelValue', false)">Close</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
import { useSnackbarStore } from '@/stores/snackbar'

export default {
  name: 'DoiLinkDialog',
  props: {
    modelValue: { type: Boolean, default: false },
    doi: { type: String, default: '' },
  },
  emits: ['update:modelValue'],
  data() {
    return { copied: false }
  },
  computed: {
    url() {
      return 'https://doi.org/' + this.doi
    },
  },
  methods: {
    legacyCopy() {
      const ta = document.createElement('textarea')
      ta.value = this.url
      ta.setAttribute('readonly', '')
      ta.style.position = 'absolute'
      ta.style.left = '-9999px'
      document.body.appendChild(ta)
      ta.select()
      let ok = false
      try { ok = document.execCommand('copy') } catch { ok = false }
      document.body.removeChild(ta)
      return ok
    },
    async copy() {
      let ok = false
      try {
        await navigator.clipboard.writeText(this.url)
        ok = true
      } catch {
        ok = this.legacyCopy()
      }
      const snackbar = useSnackbarStore()
      if (ok) {
        this.copied = true
        snackbar.trigger({ message: 'DOI link copied to clipboard', color: 'success' })
        setTimeout(() => { this.copied = false }, 1400)
      } else {
        snackbar.trigger({ message: 'Failed to copy DOI', color: 'error' })
      }
    },
  },
}
</script>

<style scoped>
/* DOI copy visual feedback */
.copied {
  color: #4CAF50 !important;
  transform: scale(1.18);
  transition: transform 160ms ease, color 160ms ease;
  animation: pop 260ms ease;
}

@keyframes pop {
  0% { transform: scale(0.9); opacity: 0.0 }
  60% { transform: scale(1.2); opacity: 1 }
  100% { transform: scale(1.0); opacity: 1 }
}
</style>
