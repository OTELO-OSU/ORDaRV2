<template>
  <v-btn
    v-if="total > limit"
    size="x-small"
    class="ml-5"
    variant="text"
    :prepend-icon="expanded ? 'mdi-minus' : 'mdi-plus'"
    :title="expanded ? 'Show less' : 'Show all'"
    @click.stop="$emit('toggle')">
    {{ expanded ? 'Show less' : `Show all (${total})` }}
  </v-btn>
</template>

<script>
export default {
  name: 'ListToggle',
  props: {
    expanded: { type: Boolean, default: false },
    total: { type: Number, required: true },
    limit: { type: Number, required: true }
  },
  emits: ['toggle']
}
</script>