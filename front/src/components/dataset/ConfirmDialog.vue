<template>
  <v-dialog :model-value="modelValue" max-width="400" @update:model-value="$emit('update:modelValue', $event)">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">{{ icon }}</v-icon>
        {{ title }}
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <slot></slot>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="$emit('update:modelValue', false)">{{ cancelText }}</v-btn>
        <v-btn v-if="confirmText" :color="confirmColor" :loading="loading" @click="$emit('confirm')">{{ confirmText }}</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
export default {
  name: 'ConfirmDialog',
  props: {
    modelValue: { type: Boolean, default: false },
    icon: { type: String, default: '' },
    title: { type: String, required: true },
    confirmText: { type: String, default: '' },
    cancelText: { type: String, default: 'Cancel' },
    confirmColor: { type: String, default: 'primary' },
    loading: { type: Boolean, default: false },
  },
  emits: ['update:modelValue', 'confirm'],
}
</script>
