<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AuthLayout from '@/Layouts/AuthLayout.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import { Eye, EyeOff } from 'lucide-vue-next';

const showPassword = ref(false);

const form = useForm({
    login: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post('/login', {
        onFinish: () => {
            form.reset('password');
            showPassword.value = false;
        },
    });
};
</script>

<template>
    <Head title="Sign In" />

    <AuthLayout>
        <div class="text-center mb-3 sm:mb-5">
            <h2 class="font-display text-xl sm:text-2xl uppercase text-primary">Hello there!</h2>
            <p class="mt-1 text-xs text-base-content/70">
                Sign in with your Leni's Nursery username or email address.
            </p>
        </div>

        <form class="space-y-3 sm:space-y-4" @submit.prevent="submit">
            <fieldset class="fieldset">
                <legend class="fieldset-legend text-xs font-semibold text-base-content">
                    Username or Email
                </legend>
                <Input
                    id="login"
                    v-model="form.login"
                    type="text"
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
                <div class="input w-full bg-base-100 border-primary/30 focus-within:border-primary focus-within:outline-none flex items-center gap-2 pr-1.5">
                    <input
                        id="password"
                        v-model="form.password"
                        :type="showPassword ? 'text' : 'password'"
                        autocomplete="current-password"
                        required
                        class="grow min-w-0 [&::-ms-reveal]:hidden [&::-ms-clear]:hidden"
                    />
                    <button
                        type="button"
                        class="btn btn-ghost btn-xs btn-square text-base-content/60 hover:text-base-content shrink-0"
                        :aria-label="showPassword ? 'Hide password' : 'Show password'"
                        :aria-pressed="showPassword"
                        @click="showPassword = !showPassword"
                    >
                        <EyeOff v-if="showPassword" class="w-4 h-4" />
                        <Eye v-else class="w-4 h-4" />
                    </button>
                </div>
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

            <Button type="submit" class="w-full mt-1 sm:mt-2" :disabled="form.processing">
                {{ form.processing ? 'Signing in...' : 'Log In' }}
            </Button>
        </form>
    </AuthLayout>
</template>
