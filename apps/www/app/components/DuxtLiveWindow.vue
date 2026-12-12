<script setup lang="ts">
import LiveWindow from '@duxt/components/DuxtLiveWindow.vue';

// duxt shows several terminals as tabs of their own. Here the language picked for the
// install command decides which one is shown.
defineOptions({ inheritAttrs: false });
const props = defineProps<{ tabs?: readonly DuxtResolved<DuxtDemoTab>[] }>();

const language = useDuxtTabSync('language');

// The page is written with the first one, so the reader's own choice has to wait.
const mounted = ref(false);
onMounted(() => (mounted.value = true));

const tab = computed(
  () =>
    (mounted.value &&
      props.tabs?.find(({ label }) => label === language.value)) ||
    props.tabs?.[0]
);
</script>

<template>
  <LiveWindow
    v-bind="$attrs"
    :key="String(tab?.label)"
    :tabs="tab ? [tab] : []"
  />
</template>
