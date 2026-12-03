<script setup lang="ts">
import type { HTMLAttributes } from "vue"
import { computed } from "vue"
import { PanelLeftClose, PanelLeftOpen } from "@lucide/vue"
import { useLocale } from "@/composables/useLocale"
import { cn } from "@/lib/utils"
import { Button } from '@/components/ui/button'
import { useSidebar } from "./utils"

const props = defineProps<{
  class?: HTMLAttributes["class"]
}>()

const { t } = useLocale()
const { isMobile, open, openMobile, toggleSidebar } = useSidebar()
const expanded = computed(() => isMobile.value ? openMobile.value : open.value)
const label = computed(() => t(
  isMobile.value
    ? (expanded.value ? 'Close menu' : 'Open menu')
    : (expanded.value ? 'Collapse sidebar' : 'Expand sidebar'),
))
</script>

<template>
  <Button
    type="button"
    data-sidebar="trigger"
    data-slot="sidebar-trigger"
    variant="outline"
    :class="cn('h-11 shrink-0 px-3 transition-colors duration-[350ms] motion-reduce:transition-none', props.class)"
    :aria-expanded="expanded"
    aria-controls="app-sidebar-navigation"
    aria-keyshortcuts="Control+B Meta+B"
    :title="label"
    @click="toggleSidebar"
  >
    <span class="relative size-4 shrink-0" aria-hidden="true">
      <PanelLeftOpen class="absolute inset-0 transition-opacity duration-[350ms] motion-reduce:transition-none" :class="expanded ? 'opacity-0' : 'opacity-100'" />
      <PanelLeftClose class="absolute inset-0 transition-opacity duration-[350ms] motion-reduce:transition-none" :class="expanded ? 'opacity-100' : 'opacity-0'" />
    </span>
    <span>{{ label }}</span>
  </Button>
</template>
