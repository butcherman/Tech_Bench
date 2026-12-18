<script setup lang="ts">
import FlashAlert from "./components/FlashAlert.vue";
</script>

<template>
    <div class="bg-content md:bg-sidebar-header">
        <FlashAlert />
        <div class="min-h-screen w-screen flex justify-center items-center">
            <slot />
        </div>
    </div>
</template>
