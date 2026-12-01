<template>
  <v-dialog :model-value="modelValue" max-width="400" @update:model-value="$emit('update:modelValue', $event)">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-share-variant</v-icon>
        Share Dataset
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text class="d-flex justify-center">
        <template v-if="isOpen">
          <v-btn color="#0A66C2" style="color:#fff" prepend-icon="mdi-linkedin" @click="shareToLinkedIn">With LinkedIn</v-btn>
          <v-btn color="orange-darken-4" class="ml-5" prepend-icon="mdi-email" @click="shareByEmail">By Mail</v-btn>
        </template>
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
export default {
  name: 'ShareDatasetDialog',
  props: {
    modelValue: { type: Boolean, default: false },
    title: { type: String, default: '' },
    isOpen: { type: Boolean, default: false },
  },
  emits: ['update:modelValue'],
  methods: {
    shareToLinkedIn() {
      const url = encodeURIComponent(window.location.href)
      window.open(`https://www.linkedin.com/sharing/share-offsite/?url=${url}`, '_blank')
    },
    shareByEmail() {
      const subject = encodeURIComponent(`Dataset: ${this.title}`)
      const body = encodeURIComponent(`Check this dataset: ${window.location.href}`)
      window.location.href = `mailto:?subject=${subject}&body=${body}`
    },
  },
}
</script>
