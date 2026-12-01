<template>
  <v-dialog :model-value="modelValue" width="400" @update:model-value="$emit('update:modelValue', $event)">
    <v-card>
      <v-card-title class="d-flex justify-center">
        <v-icon class="mr-2">mdi-download</v-icon>
        Download Metadata
      </v-card-title>
      <v-divider></v-divider>
      <v-card-text>
        <p>Choose the format for downloading the metadata:</p>
        <v-radio-group :model-value="format" mandatory hide-details="auto" @update:model-value="$emit('update:format', $event)">
          <v-radio label="JSON" value="json"></v-radio>
          <v-radio label="Datacite's xml" value="xml"></v-radio>
          <v-radio label="BibTeX" value="bibtex"></v-radio>
          <v-radio label="Dublin Core's xml" value="dublin"></v-radio>
        </v-radio-group>
      </v-card-text>
      <v-divider></v-divider>
      <v-card-actions>
        <v-spacer></v-spacer>
        <v-btn variant="text" @click="$emit('update:modelValue', false)">Cancel</v-btn>
        <v-btn color="primary" @click="$emit('download')">Download</v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script>
export default {
  name: 'MetadataDownloadDialog',
  props: {
    modelValue: { type: Boolean, default: false },
    format: { type: String, default: 'json' },
  },
  emits: ['update:modelValue', 'update:format', 'download'],
}
</script>
