<script setup>
import { computed, ref, watch } from 'vue';
import { MapPin } from 'lucide-vue-next';
import SearchableSelect from '@/Components/ui/SearchableSelect.vue';
import {
    BICOL_PROVINCES,
    composeBicolAddress,
    getBarangaysByCity,
    getCitiesByProvince,
    parseBicolAddress,
} from '@/lib/bicolLocations';

const props = defineProps({
    modelValue: { type: String, default: '' },
    compact: { type: Boolean, default: false },
    disabled: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

const province = ref('');
const city = ref('');
const barangay = ref('');
const street = ref('');
const useCustom = ref(false);
const customAddress = ref('');
const lastEmitted = ref(null);

const cityOptions = computed(() => getCitiesByProvince(province.value));
const barangayOptions = computed(() => getBarangaysByCity(province.value, city.value));

const syncFromExternal = (raw) => {
    const val = String(raw ?? '');
    if (lastEmitted.value !== null && val === lastEmitted.value) {
        return;
    }
    const parsed = parseBicolAddress(val);
    useCustom.value = parsed.isCustom;
    if (parsed.isCustom) {
        customAddress.value = parsed.street;
        province.value = '';
        city.value = '';
        barangay.value = '';
        street.value = '';
    } else {
        customAddress.value = '';
        province.value = parsed.province;
        city.value = parsed.city;
        barangay.value = parsed.barangay;
        street.value = parsed.street;
    }
};

watch(
    () => props.modelValue,
    (next) => {
        syncFromExternal(next);
    },
    { immediate: true },
);

const emitComposed = () => {
    const composed = useCustom.value
        ? customAddress.value.trim()
        : composeBicolAddress({
              province: province.value,
              city: city.value,
              barangay: barangay.value,
              street: street.value,
          });
    lastEmitted.value = composed;
    emit('update:modelValue', composed);
};

const onProvinceChange = (nextProvince) => {
    province.value = nextProvince;
    city.value = '';
    barangay.value = '';
    emitComposed();
};

const onCityChange = (nextCity) => {
    city.value = nextCity;
    barangay.value = '';
    emitComposed();
};

const onBarangayChange = (nextBarangay) => {
    barangay.value = nextBarangay;
    emitComposed();
};

const onStreetInput = () => {
    emitComposed();
};

const onCustomInput = () => {
    emitComposed();
};

const toggleCustomMode = () => {
    if (useCustom.value) {
        const parsed = parseBicolAddress(customAddress.value);
        useCustom.value = false;
        if (!parsed.isCustom) {
            province.value = parsed.province;
            city.value = parsed.city;
            barangay.value = parsed.barangay;
            street.value = parsed.street;
        } else {
            province.value = '';
            city.value = '';
            barangay.value = '';
            street.value = customAddress.value.trim();
        }
        emitComposed();
    } else {
        customAddress.value = composeBicolAddress({
            province: province.value,
            city: city.value,
            barangay: barangay.value,
            street: street.value,
        });
        useCustom.value = true;
        emitComposed();
    }
};

const fullPreview = computed(() =>
    composeBicolAddress({
        province: province.value,
        city: city.value,
        barangay: barangay.value,
        street: street.value,
    }),
);
</script>

<template>
    <div :class="['rounded-box border border-primary/20 bg-base-200/35 space-y-2', compact ? 'p-2.5' : 'p-3']">
        <div class="flex items-center justify-between gap-2">
            <span class="text-xs font-semibold text-base-content flex items-center gap-1.5">
                <MapPin class="w-3.5 h-3.5 text-primary shrink-0" />
                <span>{{ useCustom ? 'Address (Manual / Outside Bicol)' : 'Address (Bicol Preset)' }}</span>
            </span>
            <button
                type="button"
                class="link link-primary text-[11px] font-medium shrink-0"
                @click="toggleCustomMode"
            >
                {{ useCustom ? 'Use Bicol preset' : 'Outside Bicol? Type manually' }}
            </button>
        </div>

        <template v-if="!useCustom">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-[11px] font-semibold">Province</legend>
                    <SearchableSelect
                        :model-value="province"
                        :options="BICOL_PROVINCES"
                        :disabled="disabled"
                        placeholder="Select province..."
                        search-placeholder="Search province..."
                        size="sm"
                        aria-label="Province"
                        @update:model-value="onProvinceChange"
                    />
                </fieldset>

                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-[11px] font-semibold">City / Municipality</legend>
                    <SearchableSelect
                        :model-value="city"
                        :options="cityOptions"
                        :disabled="disabled || !province"
                        :placeholder="province ? 'Select city / town...' : 'Select province first'"
                        search-placeholder="Search city or town..."
                        size="sm"
                        aria-label="City or Municipality"
                        @update:model-value="onCityChange"
                    />
                </fieldset>

                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-[11px] font-semibold">Barangay</legend>
                    <SearchableSelect
                        :model-value="barangay"
                        :options="barangayOptions"
                        :disabled="disabled || !city"
                        :placeholder="city ? 'Select barangay...' : 'Select city / town first'"
                        search-placeholder="Search barangay..."
                        size="sm"
                        aria-label="Barangay"
                        @update:model-value="onBarangayChange"
                    />
                </fieldset>

                <fieldset class="fieldset">
                    <legend class="fieldset-legend text-[11px] font-semibold">Street / House No. / Purok</legend>
                    <input
                        v-model="street"
                        type="text"
                        :disabled="disabled"
                        placeholder="e.g. Purok 2, 123 Rizal St."
                        class="input input-sm w-full bg-base-100 border-primary/30 text-xs"
                        @input="onStreetInput"
                    />
                </fieldset>
            </div>

            <div class="text-[11px] text-base-content/70 truncate pt-0.5">
                <span class="font-semibold text-base-content/85">Saved as:</span> {{ fullPreview || 'N/A' }}
            </div>
        </template>

        <fieldset v-else class="fieldset">
            <input
                v-model="customAddress"
                type="text"
                :disabled="disabled"
                placeholder="Type full address (e.g. Quezon City, Metro Manila)"
                class="input input-sm w-full bg-base-100 border-primary/30 text-xs"
                @input="onCustomInput"
            />
        </fieldset>
    </div>
</template>
