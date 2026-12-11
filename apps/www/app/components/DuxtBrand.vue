<script setup lang="ts">
// Replaces duxt's DuxtBrand, whose fallback beside the title is a generic book
// icon. The site's mark is the shield of public/favicon.svg, so header and
// footer show the same one as the browser tab.
const props = withDefaults(defineProps<{ size?: 'sm' | 'md' }>(), {
  size: 'md'
});

const duxt = useDuxtConfig();

const iconSize = computed(() => (props.size === 'sm' ? 'size-4' : 'size-5'));
</script>

<template>
  <Icon name="lucide:shield-check" :class="[iconSize, 'text-primary']" />
  {{ duxt.title }}
</template>
