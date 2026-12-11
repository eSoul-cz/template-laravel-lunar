<script setup lang="ts">
import AppLayout from '@/layouts/AppLayout.vue';
import { Head } from '@inertiajs/vue3';

defineProps<{
    name: string;
}>();
</script>

<template>
    <Head title="Welcome" />
    <AppLayout>
        <h1>{{ name }}</h1>
        <p>Inertia 3 + Vue 3 + the eSoul design system are running. Replace this page in <code>resources/js/pages/Welcome.vue</code>.</p>
    </AppLayout>
</template>
