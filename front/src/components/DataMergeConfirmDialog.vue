<template>
  <v-dialog v-model="showDialog" max-width="700px" persistent>
    <v-card>
      <!-- Header -->
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-file-compare</v-icon>
        Review Data Conflicts
      </v-card-title>

      <v-divider></v-divider>

      <!-- Content -->
      <v-card-text class="pa-6">
        <p class="text-body-2 mb-4">
          Some fields already have values. Please choose which data to keep:
        </p>

        <!-- Conflicts List -->
        <div class="conflicts-container">
          <div v-for="(conflict, index) in fields" :key="index" class="conflict-item mb-6 pa-4 border rounded">
            <!-- Field Name -->
            <h4 class="text-subtitle-2 font-weight-bold mb-4">{{ conflict.label }}</h4>

            <!-- Existing Value (Current) -->
            <div class="mb-4">
              <v-radio-group v-model="selectedValues[conflict.key]">
                <v-radio :value="'keep'" class="mb-2">
                  <template #label>
                    <div class="ml-2">
                      <div class="text-body-2 font-weight-bold" color="success">Keep your form values</div>
                      <div class="text-caption" color="secondary">{{ truncateText(conflict.current, 80) }}</div>
                    </div>
                  </template>
                </v-radio>
              </v-radio-group>
            </div>

            <!-- New Value (Replace) -->
            <div>
              <v-radio-group v-model="selectedValues[conflict.key]">
                <v-radio :value="'replace'" class="mb-2">
                  <template #label>
                    <div class="ml-2">
                      <div class="text-body-2 font-weight-bold" color="primary">Use template data</div>
                      <div class="text-caption text-grey">{{ truncateText(conflict.new, 80) }}</div>
                    </div>
                  </template>
                </v-radio>
              </v-radio-group>
            </div>
          </div>
        </div>
      </v-card-text>

      <!-- Footer -->
      <v-divider></v-divider>
      <v-card-actions class="pa-4">
        <v-spacer></v-spacer>
        <v-btn variant="tonal" @click="cancel">
          Cancel
        </v-btn>
        <v-btn color="primary" @click="confirm">
          Merge Data
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { ref, computed, watch } from 'vue'

const props = defineProps({
  modelValue: {
    type: Boolean,
    default: false
  },
  conflicts: {
    type: Array,
    default: () => []
  }
})

const emit = defineEmits(['update:modelValue', 'confirm', 'cancel'])

const showDialog = computed({
  get: () => props.modelValue,
  set: (value) => emit('update:modelValue', value)
})

// Alias conflicts as fields for template
const fields = computed(() => props.conflicts)

// Track user choices for each field (keep or replace)
const selectedValues = ref({})

// Initialize selected values when conflicts change
watch(() => props.conflicts, (newConflicts) => {
  selectedValues.value = {}
  newConflicts.forEach(conflict => {
    selectedValues.value[conflict.key] = 'keep' // Default to keeping current
  })
}, { immediate: true })

/**
 * Truncate text to specified length
 */
const truncateText = (text, length = 80) => {
  if (!text) return '(empty)'
  const str = String(text)
  if (str.length <= length) return str
  return str.substring(0, length) + '...'
}

/**
 * Handle confirm action
 */
const confirm = () => {
  emit('confirm', selectedValues.value)
  showDialog.value = false
}

/**
 * Handle cancel action
 */
const cancel = () => {
  emit('cancel')
  showDialog.value = false
}
</script>

<style scoped>
.conflicts-container {
  max-height: 400px;
  overflow-y: auto;
}

.conflict-item {
  border: 1px solid rgba(0, 0, 0, 0.12);
  border-radius: 4px;
  background-color: rgba(0, 0, 0, 0.02);
}

.conflict-item:hover {
  background-color: rgba(0, 0, 0, 0.04);
}

</style>
