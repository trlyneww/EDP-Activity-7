<script setup>
import { computed } from 'vue';
import { Head, useForm, usePage } from '@inertiajs/vue3';
import AppLayout from '@/Layouts/AppLayout.vue';
import Card from '@/Components/ui/Card.vue';
import Button from '@/Components/ui/Button.vue';
import Input from '@/Components/ui/Input.vue';
import Badge from '@/Components/ui/Badge.vue';
import { useConfirm } from '@/composables/useConfirm';

const { confirmAction } = useConfirm();

const page = usePage();
const user = computed(() => page.props.auth.user);

const profileForm = useForm({
    first_name: user.value?.first_name ?? '',
    last_name: user.value?.last_name ?? '',
    email: user.value?.email ?? '',
    phone_number: user.value?.phone_number ?? '',
    address: user.value?.address ?? '',
});

const passwordForm = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const saveProfile = async () => {
    const ok = await confirmAction({
        title: 'Save Profile Changes?',
        message: 'Update your account contact details?',
        confirmText: 'Proceed',
        cancelText: 'No',
    });
    if (ok) {
        profileForm.put('/profile');
    }
};

const savePassword = async () => {
    const ok = await confirmAction({
        title: 'Update Password?',
        message: 'Are you sure you want to change your account password?',
        confirmText: 'Proceed',
        cancelText: 'No',
        variant: 'warning',
    });
    if (ok) {
        passwordForm.put('/profile/password', {
            onSuccess: () => passwordForm.reset(),
        });
    }
};
</script>

<template>
    <Head title="Profile" />

    <AppLayout>
        <template #header>
            <div class="flex items-center justify-between w-full">
                <div>
                    <h1 class="font-display text-lg uppercase text-primary">Profile</h1>
                    <p class="text-xs text-base-content/70">Manage your contact details and password</p>
                </div>
                <Badge variant="success">{{ user.username }} · {{ user.status }}</Badge>
            </div>
        </template>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6 max-w-5xl">
            <Card>
                <template #header>
                    <h2 class="text-sm font-semibold text-base-content">Personal Details</h2>
                </template>

                <form class="space-y-3" @submit.prevent="saveProfile">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">First Name</legend>
                            <Input v-model="profileForm.first_name" placeholder="First name" />
                            <p v-if="profileForm.errors.first_name" class="mt-1 text-xs text-error">
                                {{ profileForm.errors.first_name }}
                            </p>
                        </fieldset>
                        <fieldset class="fieldset">
                            <legend class="fieldset-legend text-xs font-semibold">Last Name</legend>
                            <Input v-model="profileForm.last_name" placeholder="Last name" />
                            <p v-if="profileForm.errors.last_name" class="mt-1 text-xs text-error">
                                {{ profileForm.errors.last_name }}
                            </p>
                        </fieldset>
                    </div>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Email Address</legend>
                        <Input v-model="profileForm.email" type="email" required />
                        <p v-if="profileForm.errors.email" class="mt-1 text-xs text-error">
                            {{ profileForm.errors.email }}
                        </p>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Phone Number</legend>
                        <Input v-model="profileForm.phone_number" placeholder="09XX..." />
                        <p v-if="profileForm.errors.phone_number" class="mt-1 text-xs text-error">
                            {{ profileForm.errors.phone_number }}
                        </p>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Address</legend>
                        <Input v-model="profileForm.address" placeholder="Nursery / office address" />
                        <p v-if="profileForm.errors.address" class="mt-1 text-xs text-error">
                            {{ profileForm.errors.address }}
                        </p>
                    </fieldset>

                    <div class="pt-2">
                        <Button type="submit" :disabled="profileForm.processing">
                            {{ profileForm.processing ? 'Saving...' : 'Save Changes' }}
                        </Button>
                    </div>
                </form>
            </Card>

            <Card>
                <template #header>
                    <h2 class="text-sm font-semibold text-base-content">Change Password</h2>
                </template>

                <form class="space-y-3" @submit.prevent="savePassword">
                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Current Password</legend>
                        <Input v-model="passwordForm.current_password" type="password" required />
                        <p v-if="passwordForm.errors.current_password" class="mt-1 text-xs text-error">
                            {{ passwordForm.errors.current_password }}
                        </p>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">New Password</legend>
                        <Input v-model="passwordForm.password" type="password" required />
                        <p v-if="passwordForm.errors.password" class="mt-1 text-xs text-error">
                            {{ passwordForm.errors.password }}
                        </p>
                    </fieldset>

                    <fieldset class="fieldset">
                        <legend class="fieldset-legend text-xs font-semibold">Confirm New Password</legend>
                        <Input v-model="passwordForm.password_confirmation" type="password" required />
                    </fieldset>

                    <div class="pt-2">
                        <Button type="submit" variant="secondary" :disabled="passwordForm.processing">
                            {{ passwordForm.processing ? 'Updating...' : 'Update Password' }}
                        </Button>
                    </div>
                </form>
            </Card>
        </div>
    </AppLayout>
</template>
