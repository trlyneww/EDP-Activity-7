<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import AuthLayout from '@/Layouts/AuthLayout.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';

const form = useForm({
    login: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post('/login', {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <Head title="Sign In" />

    <AuthLayout>
        <div class="text-center mb-6">
            <h2 class="font-display text-2xl uppercase text-primary">Hello there!</h2>
            <p class="mt-1.5 text-xs text-base-content/70">
                Sign in with your RootStock username or email address.
            </p>
        </div>

        <form class="space-y-4" @submit.prevent="submit">
            <fieldset class="fieldset">
                <legend class="fieldset-legend text-xs font-semibold text-base-content">
                    Username or Email
                </legend>
                <Input
                    id="login"
                    v-model="form.login"
                    type="text"
                    placeholder="admin or justin123@gmail.com"
                    autocomplete="username"
                    required
                />
                <p v-if="form.errors.login" class="mt-1 text-xs text-error">
                    {{ form.errors.login }}
                </p>
            </fieldset>

            <fieldset class="fieldset">
                <legend class="fieldset-legend text-xs font-semibold text-base-content">
                    Password
                </legend>
                <Input
                    id="password"
                    v-model="form.password"
                    type="password"
                    placeholder="••••••••"
                    autocomplete="current-password"
                    required
                />
                <p v-if="form.errors.password" class="mt-1 text-xs text-error">
                    {{ form.errors.password }}
                </p>
            </fieldset>

            <label class="flex items-center gap-2.5 text-xs text-base-content/80 cursor-pointer select-none pt-1">
                <input
                    v-model="form.remember"
                    type="checkbox"
                    class="checkbox checkbox-primary checkbox-sm"
                />
                <span>Keep me signed in</span>
            </label>

            <Button type="submit" class="w-full mt-2" :disabled="form.processing">
                {{ form.processing ? 'Signing in...' : 'Log In' }}
            </Button>
        </form>
    </AuthLayout>
</template>
