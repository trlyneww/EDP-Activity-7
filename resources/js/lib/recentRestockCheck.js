export async function fetchRecentRestocks({ plantIds = [], restockedAt = '' } = {}) {
    try {
        const params = new URLSearchParams();
        const cleanedIds = Array.from(
            new Set((plantIds || []).map((id) => Number(id)).filter((id) => Number.isFinite(id) && id > 0)),
        );
        if (cleanedIds.length > 0) {
            params.set('plant_ids', cleanedIds.join(','));
        }
        if (restockedAt) {
            params.set('restocked_at', restockedAt);
        }

        const qs = params.toString();
        const res = await fetch(`/inventory/restocks/recent-check${qs ? `?${qs}` : ''}`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
        if (!res.ok) {
            return { window_days: 3, matching_restocks: [], recent_restocks: [] };
        }
        return await res.json();
    } catch {
        return { window_days: 3, matching_restocks: [], recent_restocks: [] };
    }
}

export function formatRecentRestockLines(batches = [], { showMatchingItems = true, maxRows = 4 } = {}) {
    const list = Array.isArray(batches) ? batches : [];
    const visible = list.slice(0, maxRows);

    const lines = visible.map((batch) => {
        const parts = [`Batch #${batch.id}`, `${batch.when_label || batch.restocked_at} (${batch.restocked_at})`];
        if (batch.recorded_by) {
            parts.push(`by ${batch.recorded_by}`);
        }
        if (batch.supplier_name) {
            parts.push(`from ${batch.supplier_name}`);
        }

        let summary = '';
        if (showMatchingItems && Array.isArray(batch.matching_items) && batch.matching_items.length > 0) {
            const shownItems = batch.matching_items.slice(0, 4).map((i) => `${i.plant_name} (+${i.quantity})`);
            const extraCount = batch.matching_items.length - shownItems.length;
            summary = ` — ${shownItems.join(', ')}${extraCount > 0 ? ` +${extraCount} more` : ''}`;
        } else {
            summary = ` · ${batch.total_units} unit(s) across ${batch.items_count} plant(s)`;
        }

        return `• ${parts.join(' · ')}${summary}`;
    });

    if (list.length > maxRows) {
        lines.push(`...and ${list.length - maxRows} more recent restock(s)`);
    }

    return lines.join('\n');
}
