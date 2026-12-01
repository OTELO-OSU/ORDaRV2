<script setup>
import { ref, shallowRef, watch } from 'vue';

const props = defineProps({
  label: {
    type: String,
    default: 'Source',
  },
  required: {
    type: Boolean,
    default: false,
  },
  tree: {
    type: Array,
    required: true,
  },
  modelValue: {
    type: [String, Number, Object],
    default: null,
  },
});

const emit = defineEmits(['update:modelValue']);
const selected = ref([]);
const open = shallowRef([1, 2]);
const search = shallowRef(null);
const menu = ref(false);

function removeAccents(value) {
  return String(value).normalize('NFD').replace(/[\u0300-\u036f]/g, '');
}

function filter(value, query) {
  if (!value || !query) return false;
  return removeAccents(value).toLowerCase().includes(removeAccents(query).toLowerCase());
}

watch(selected, (val) => {
  if (val.length) {
    search.value = val[0]?.label || '';
    emit('update:modelValue', val[0]?.id || val[0]?.label);
    menu.value = false;
  } else {
    emit('update:modelValue', null);
  }
});

watch(search, (query) => {
  if (selected.value.length && query !== selected.value[0]?.label) {
    selected.value = [];
  }
});

watch(
  () => [props.modelValue, props.tree],
  ([modelValue, treeItems]) => {
    if ((modelValue === null || modelValue === undefined) || !treeItems.length) return;

    // Accept modelValue as primitive (string|number) or object {id, label}
    const target = (typeof modelValue === 'object' && modelValue !== null) ? (modelValue.id ?? modelValue.label) : modelValue

    function findItem(items, id) {
      for (const i of items) {
        // Prefer searching children first so deeper (child) matches win over parent matches
        if (i.children) {
          const found = findItem(i.children, id);
          if (found) return found;
        }
        if (String(i.id) === String(id) || String(i.label) === String(id)) return i;
      }
      return null;
    }

    const found = findItem(treeItems, target);
    if (found) {
      selected.value = [found];
      search.value = found.label;
    }
  },
  { immediate: true, deep: true },
);

function clearSelection() {
  selected.value = [];
  search.value = null;
  emit('update:modelValue', null);
}

</script>

<template>
  <v-menu v-model="menu" :close-on-content-click="false" offset-y>
    <template v-slot:activator="{ props }">
      <v-text-field
        append-inner-icon="mdi-menu-down"
        v-bind="props"
        v-model="search"
        @focus="menu = true"
        @click="menu = true"
        clear-icon="mdi-close-circle-outline"
        @click:clear="clearSelection"
        :label="label"
        :rules="required ? [() => selected.length > 0 || 'Ce champ est requis'] : []"
        clearable
        flat
      ></v-text-field>
    </template>
    <v-sheet max-height="400" overflow-y="auto">
      <v-treeview
        v-model:opened="open"
        :custom-filter="filter"
        :items="tree"
        :item-title="(item) => item.label"
        :search="search"
        return-object
        item-value="id"
        open-on-click
        v-model="selected"
        indent-lines="default"
      />
    </v-sheet>
  </v-menu>
</template>
