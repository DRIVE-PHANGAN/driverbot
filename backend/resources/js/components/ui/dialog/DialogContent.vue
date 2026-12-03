<script setup lang="ts">
import type { DialogContentEmits, DialogContentProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from "vue"
import { X } from "@lucide/vue"
import { reactiveOmit } from "@vueuse/core"
import {
  DialogClose,
  DialogContent,
  DialogPortal,
  injectDialogRootContext,
  useForwardPropsEmits,
} from "reka-ui"
import { cn } from "@/lib/utils"
import DialogOverlay from "./DialogOverlay.vue"
import { dialogViewportStyle, focusedFieldScrollDelta } from "@/lib/dialogViewport"

defineOptions({
  inheritAttrs: false,
})

const props = withDefaults(defineProps<DialogContentProps & { class?: HTMLAttributes["class"], showCloseButton?: boolean, viewportScroll?: boolean }>(), {
  showCloseButton: true,
  viewportScroll: false,
})
const emits = defineEmits<DialogContentEmits>()

const delegatedProps = reactiveOmit(props, "class", "showCloseButton", "viewportScroll")

const forwarded = useForwardPropsEmits(delegatedProps, emits)
const viewportStyle = ref<Record<string, string>>()
const rootContext = injectDialogRootContext()
let stopViewportWatch: (() => void) | undefined

function revealFocusedField(event?: FocusEvent) {
  if (!props.viewportScroll) return
  const field = event?.target ?? document.activeElement
  if (!(field instanceof HTMLElement)) return
  const content = field.closest<HTMLElement>('[data-dialog-viewport-scroll="true"]')
  if (!content) return
  const bounds = content.getBoundingClientRect()
  const fieldBounds = field.getBoundingClientRect()
  content.scrollTop += focusedFieldScrollDelta(bounds.top, bounds.bottom, fieldBounds.top, fieldBounds.bottom)
}

async function updateViewport() {
  if (!props.viewportScroll) return
  const viewport = window.visualViewport
  viewportStyle.value = dialogViewportStyle({ height: viewport?.height ?? window.innerHeight, offsetTop: viewport?.offsetTop ?? 0 })
  await nextTick()
  revealFocusedField()
}

onMounted(() => {
  stopViewportWatch = watch(() => props.viewportScroll && rootContext.open.value, (open, _previous, onCleanup) => {
    if (!open) return
    void updateViewport()
    const viewport = window.visualViewport
    viewport?.addEventListener('resize', updateViewport)
    viewport?.addEventListener('scroll', updateViewport)
    window.addEventListener('resize', updateViewport)
    onCleanup(() => {
      viewport?.removeEventListener('resize', updateViewport)
      viewport?.removeEventListener('scroll', updateViewport)
      window.removeEventListener('resize', updateViewport)
    })
  }, { immediate: true })
})
onBeforeUnmount(() => {
  stopViewportWatch?.()
})
</script>

<template>
  <DialogPortal>
    <DialogOverlay />
    <DialogContent
      data-slot="dialog-content"
      v-bind="{ ...$attrs, ...forwarded }"
      :data-dialog-viewport-scroll="props.viewportScroll ? 'true' : undefined"
      :style="props.viewportScroll ? viewportStyle : undefined"
      @focusin="revealFocusedField"
      :class="
        cn(
          'bg-background data-[state=open]:animate-in data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:fade-in-0 data-[state=closed]:zoom-out-95 data-[state=open]:zoom-in-95 fixed top-[50%] left-[50%] z-50 grid w-full max-w-[calc(100%-2rem)] translate-x-[-50%] translate-y-[-50%] gap-4 rounded-lg border p-6 shadow-lg duration-200 sm:max-w-lg',
          props.class,
          props.viewportScroll && 'dialog-viewport-scroll',
        )"
    >
      <slot />

      <DialogClose
        v-if="showCloseButton"
        data-slot="dialog-close"
        class="ring-offset-background focus:ring-ring data-[state=open]:bg-accent data-[state=open]:text-muted-foreground absolute top-4 right-4 rounded-xs opacity-70 transition-opacity hover:opacity-100 focus:ring-2 focus:ring-offset-2 focus:outline-hidden disabled:pointer-events-none [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4"
      >
        <X />
        <span class="sr-only">Close</span>
      </DialogClose>
    </DialogContent>
  </DialogPortal>
</template>

<style scoped>
.dialog-viewport-scroll {
  max-height: calc(100dvh - 2rem);
  overflow-y: auto;
  overscroll-behavior: contain;
  -webkit-overflow-scrolling: touch;
  scroll-padding-block: 1rem;
  animation-duration: 350ms;
  transition: opacity 350ms ease, border-color 350ms ease;
}
@media (prefers-reduced-motion: reduce) {
  .dialog-viewport-scroll { animation: none; transition: none; scroll-behavior: auto; }
}
</style>
