import { ORDER_STATUS_LABELS, PRICE_TYPE_LABELS } from '@/lib/statusStyles';
import { formatInvoicePlantLabel } from '@/lib/plantSize';

function fmtMoney(val) {
    return (
        'PHP ' +
        Number(val || 0).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        })
    );
}

function fmtDate(raw) {
    if (raw && /^\d{4}-\d{2}-\d{2}/.test(String(raw))) {
        const [y, m, d] = String(raw).slice(0, 10).split('-');
        return `${m} / ${d} / ${y}`;
    }
    const now = new Date();
    const m = String(now.getMonth() + 1).padStart(2, '0');
    const d = String(now.getDate()).padStart(2, '0');
    const y = now.getFullYear();
    return `${m} / ${d} / ${y}`;
}

function wrapLines(ctx, text, maxWidth) {
    const str = String(text || '');
    if (!str) return [''];
    const words = str.split(/\s+/);
    const lines = [];
    let current = '';

    for (const w of words) {
        const candidate = current ? `${current} ${w}` : w;
        if (ctx.measureText(candidate).width <= maxWidth) {
            current = candidate;
        } else {
            if (current) lines.push(current);
            current = w;
        }
    }
    if (current) lines.push(current);
    return lines.length > 0 ? lines : [''];
}

export function exportInvoicePng(order, mode = 'customer') {
    if (!order) return Promise.resolve();

    const isAdmin = mode === 'admin';
    const width = isAdmin ? 920 : 760;
    const padX = 48;
    const padY = 44;
    const contentWidth = width - padX * 2;
    const dpr = 2;

    const probeCanvas = document.createElement('canvas');
    const probeCtx = probeCanvas.getContext('2d');
    const items = Array.isArray(order.items) ? order.items : [];

    // Pre-calculate wrapped rows so total canvas height never clips
    probeCtx.font = '14px Arial, Helvetica, sans-serif';
    const addrLines = wrapLines(probeCtx, order.customer_address || 'N/A', contentWidth * 0.52);

    const rowData = items.map((item) => {
        probeCtx.font = 'bold 14px Arial, Helvetica, sans-serif';
        const nameMaxW = isAdmin ? 245 : 295;
        const nameLines = wrapLines(probeCtx, formatInvoicePlantLabel(item.plant_name || 'Plant', item.plant_size), nameMaxW);
        const isFreebie = Boolean(item.is_freebie);
        const hasDisc = !isFreebie && Number(item.item_discount || 0) > 0;
        const rowH = Math.max(40, nameLines.length * 18 + (isFreebie || hasDisc ? 16 : 0) + 16);
        return { item, nameLines, isFreebie, hasDisc, rowH };
    });

    const isPartial = !isAdmin && order.status === 'partially_delivered';
    const headerHeight = isPartial ? 104 : 82;
    const metaHeight = isAdmin
        ? Math.max(105, 52 + addrLines.length * 20)
        : Math.max(210, 148 + addrLines.length * 20);
    const tableHeadHeight = 40;
    const tableBodyHeight = rowData.length > 0 ? rowData.reduce((s, r) => s + r.rowH, 0) : 56;
    const discountRowH = !isAdmin && Number(order.order_discount || 0) > 0 ? 30 : 0;
    const shippingRowH = !isAdmin && Number(order.shipping_fee || 0) > 0 ? 30 : 0;
    const adminAdjH = isAdmin && (Number(order.order_discount || 0) > 0 || Number(order.shipping_fee || 0) > 0) ? 28 : 0;
    const summaryHeight = isAdmin ? 140 + adminAdjH : 62 + discountRowH + shippingRowH;
    const footerHeight = 40;
    const totalHeight = padY * 2 + headerHeight + metaHeight + tableHeadHeight + tableBodyHeight + summaryHeight + footerHeight;

    const canvas = document.createElement('canvas');
    canvas.width = width * dpr;
    canvas.height = totalHeight * dpr;

    const ctx = canvas.getContext('2d');
    ctx.scale(dpr, dpr);

    // Pure white printable background
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, width, totalHeight);

    let y = padY;

    // Top bar (thick dark rule + title)
    if (isAdmin) {
        const badgeText = 'ADMIN AUDIT VIEW';
        ctx.font = 'bold 11px Arial, Helvetica, sans-serif';
        const badgeW = ctx.measureText(badgeText).width + 20;
        ctx.fillStyle = '#dbeafe';
        ctx.fillRect(width - padX - badgeW, y, badgeW, 22);
        ctx.fillStyle = '#1d4ed8';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(badgeText, width - padX - badgeW / 2, y + 11);

        y += 28;
        ctx.textAlign = 'right';
        ctx.textBaseline = 'alphabetic';
        ctx.font = '900 28px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#1e2d3d';
        const title = 'ADMIN INVOICE';
        const titleW = ctx.measureText(title).width;
        ctx.fillText(title, width - padX, y + 24);

        ctx.fillStyle = '#1e2d3d';
        ctx.fillRect(padX, y + 16, contentWidth - titleW - 18, 2);
        y += 50;
    } else {
        if (isPartial) {
            const badgeText = 'PARTIALLY DELIVERED';
            ctx.font = 'bold 11px Arial, Helvetica, sans-serif';
            const badgeW = ctx.measureText(badgeText).width + 20;
            ctx.fillStyle = '#fef3c7';
            ctx.fillRect(width - padX - badgeW, y, badgeW, 22);
            ctx.fillStyle = '#b45309';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(badgeText, width - padX - badgeW / 2, y + 11);
            y += 28;
        }
        ctx.textAlign = 'right';
        ctx.textBaseline = 'alphabetic';
        ctx.font = '900 30px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#1e2d3d';
        const title = 'INVOICE';
        const titleW = ctx.measureText(title).width;
        ctx.fillText(title, width - padX, y + 26);

        ctx.fillStyle = '#1e2d3d';
        ctx.fillRect(padX, y + 18, contentWidth - titleW - 18, 2);
        y += 56;
    }

    // Meta grid
    const metaStartY = y;
    ctx.textAlign = 'left';
    ctx.font = 'bold 13px Arial, Helvetica, sans-serif';
    ctx.fillStyle = '#1e2d3d';
    ctx.fillText(isAdmin ? 'CUSTOMER INFORMATION:' : 'ISSUED TO:', padX, y);
    y += 20;

    ctx.font = 'bold 14px Arial, Helvetica, sans-serif';
    ctx.fillStyle = '#1e293b';
    ctx.fillText(order.customer_name || 'Valued Customer', padX, y);
    y += 20;

    ctx.font = '14px Arial, Helvetica, sans-serif';
    ctx.fillStyle = '#4b5563';
    for (const line of addrLines) {
        ctx.fillText(line, padX, y);
        y += 19;
    }
    ctx.fillText(order.customer_contact || 'N/A', padX, y);
    y += 22;

    if (!isAdmin) {
        y += 6;
        ctx.font = 'bold 13px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#1e2d3d';
        ctx.fillText('FROM:', padX, y);
        y += 20;

        ctx.font = 'bold 14px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#1e293b';
        ctx.fillText("Leni's Nursery", padX, y);
        y += 19;

        ctx.font = '14px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#4b5563';
        for (const nurseryLine of [
            'Sitio Mabatano, Purok 7,',
            'Brgy. Bubulusan, Guinobatan,',
            'Albay, 4503',
            '09764718866',
        ]) {
            ctx.fillText(nurseryLine, padX, y);
            y += 19;
        }
    }

    // Meta right column
    let ry = metaStartY;
    ctx.textAlign = 'right';
    const rightMetaRows = isAdmin
        ? [
              ['ORDER NO:', `#${order.id}`],
              ['DATE:', fmtDate(order.ordered_at)],
              ['STATUS:', String(ORDER_STATUS_LABELS[order.status] ?? order.status ?? '').toUpperCase()],
              ['TIER:', String(PRICE_TYPE_LABELS[order.price_type] ?? order.price_type ?? '').toUpperCase()],
          ]
        : [
              ['INVOICE NO:', `#${order.id}`],
              ['DATE:', fmtDate(order.ordered_at)],
              ['TIER:', PRICE_TYPE_LABELS[order.price_type] ?? order.price_type ?? 'Retail'],
          ];

    for (const [k, v] of rightMetaRows) {
        ctx.font = '600 14px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#4b5563';
        const valW = ctx.measureText(v).width;
        ctx.fillText(v, width - padX, ry);

        ctx.font = 'bold 14px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#1e2d3d';
        ctx.fillText(k, width - padX - valW - 8, ry);
        ry += 24;
    }

    y = Math.max(y, ry) + 18;

    // Table columns
    const cols = isAdmin
        ? [
              { label: 'PRODUCT', x: padX + 12, align: 'left' },
              { label: 'QTY', x: padX + 310, align: 'center' },
              { label: 'COST PRICE', x: padX + 445, align: 'right' },
              { label: 'SELLING PRICE', x: padX + 585, align: 'right' },
              { label: 'TOTAL AMOUNT', x: padX + 715, align: 'right' },
              { label: 'PROFIT', x: width - padX - 12, align: 'right' },
          ]
        : [
              { label: 'PRODUCT', x: padX + 14, align: 'left' },
              { label: 'QUANTITY', x: padX + 380, align: 'center' },
              { label: 'PRICE', x: padX + 515, align: 'right' },
              { label: 'AMOUNT', x: width - padX - 14, align: 'right' },
          ];

    // Table header
    ctx.fillStyle = isAdmin ? '#1e293b' : '#f4f6f8';
    ctx.fillRect(padX, y, contentWidth, tableHeadHeight);
    if (!isAdmin) {
        ctx.fillStyle = '#e2e8f0';
        ctx.fillRect(padX, y, contentWidth, 1);
        ctx.fillRect(padX, y + tableHeadHeight - 1, contentWidth, 1);
    }

    ctx.fillStyle = isAdmin ? '#ffffff' : '#1e2d3d';
    ctx.font = 'bold 12px Arial, Helvetica, sans-serif';
    ctx.textBaseline = 'middle';
    for (const c of cols) {
        ctx.textAlign = c.align;
        ctx.fillText(c.label, c.x, y + tableHeadHeight / 2);
    }
    y += tableHeadHeight;

    // Table body
    if (rowData.length === 0) {
        ctx.fillStyle = '#6b7280';
        ctx.font = '14px Arial, Helvetica, sans-serif';
        ctx.textAlign = 'center';
        ctx.fillText('No items in this order.', width / 2, y + 28);
        y += 56;
    } else {
        for (const { item, nameLines, isFreebie, hasDisc, rowH } of rowData) {
            const centerY = y + rowH / 2;
            ctx.textAlign = 'left';
            ctx.textBaseline = 'alphabetic';
            ctx.font = '600 14px Arial, Helvetica, sans-serif';
            ctx.fillStyle = '#1e293b';

            let ly = y + 22;
            for (const nl of nameLines) {
                ctx.fillText(nl, cols[0].x, ly);
                ly += 18;
            }
            if (isFreebie) {
                ctx.font = 'bold 11px Arial, Helvetica, sans-serif';
                ctx.fillStyle = '#075b3e';
                ctx.fillText('FREEBIE', cols[0].x, ly);
            } else if (hasDisc) {
                ctx.font = '12px Arial, Helvetica, sans-serif';
                ctx.fillStyle = '#075b3e';
                ctx.fillText(`Bulk disc -${fmtMoney(item.item_discount)}/ea`, cols[0].x, ly);
            }

            ctx.textBaseline = 'middle';
            ctx.font = '14px Arial, Helvetica, sans-serif';
            ctx.fillStyle = '#374151';
            ctx.textAlign = 'center';
            ctx.fillText(String(item.quantity), cols[1].x, centerY);

            if (isAdmin) {
                const cost = Number(item.cost_price || 0);
                const unit = isFreebie ? 0 : Number(item.unit_price || 0);
                const lineTotal = isFreebie ? 0 : Number(item.line_total || unit * Number(item.quantity || 0));
                const lineProfit = lineTotal - cost * Number(item.quantity || 0);

                ctx.textAlign = 'right';
                ctx.fillText(fmtMoney(cost), cols[2].x, centerY);
                ctx.fillText(isFreebie ? 'FREE' : fmtMoney(unit), cols[3].x, centerY);
                ctx.font = 'bold 14px Arial, Helvetica, sans-serif';
                ctx.fillStyle = isFreebie ? '#075b3e' : '#1e293b';
                ctx.fillText(isFreebie ? 'FREE' : fmtMoney(lineTotal), cols[4].x, centerY);
                ctx.fillStyle = lineProfit >= 0 ? '#075b3e' : '#b91c1c';
                ctx.fillText(fmtMoney(lineProfit), cols[5].x, centerY);
            } else {
                ctx.textAlign = 'right';
                ctx.fillText(isFreebie ? 'FREE' : fmtMoney(item.unit_price), cols[2].x, centerY);
                ctx.font = 'bold 14px Arial, Helvetica, sans-serif';
                ctx.fillStyle = isFreebie ? '#075b3e' : '#1e293b';
                ctx.fillText(isFreebie ? 'FREE' : fmtMoney(item.line_total), cols[3].x, centerY);
            }

            y += rowH;
            ctx.fillStyle = '#f1f5f9';
            ctx.fillRect(padX, y - 1, contentWidth, 1);
        }
    }

    y += 18;

    // Summary section
    if (isAdmin) {
        const adjParts = [];
        if (Number(order.order_discount || 0) > 0) {
            adjParts.push(`Order Discount: -${fmtMoney(order.order_discount)}`);
        }
        if (Number(order.shipping_fee || 0) > 0) {
            adjParts.push(`Shipping Fee: +${fmtMoney(order.shipping_fee)}`);
        }
        if (adjParts.length > 0) {
            ctx.textAlign = 'right';
            ctx.textBaseline = 'middle';
            ctx.font = '600 13px Arial, Helvetica, sans-serif';
            ctx.fillStyle = '#475569';
            ctx.fillText(adjParts.join('    ·    '), width - padX - 8, y + 10);
            y += 28;
        }

        const boxH = 88;
        ctx.fillStyle = '#f8fafc';
        ctx.fillRect(padX, y, contentWidth, boxH);
        ctx.strokeStyle = '#e2e8f0';
        ctx.lineWidth = 1.5;
        ctx.strokeRect(padX, y, contentWidth, boxH);

        const metrics = [
            { label: 'TOTAL REVENUE', value: fmtMoney(order.net_total), color: '#1e293b' },
            { label: 'TOTAL COST', value: fmtMoney(order.total_cost), color: '#475569' },
            { label: 'TOTAL PROFIT', value: fmtMoney(order.net_profit), color: Number(order.net_profit || 0) >= 0 ? '#075b3e' : '#b91c1c' },
        ];
        const staffNames = [order.personnel_name, order.secondary_personnel_name].filter(Boolean);
        if (staffNames.length > 0) {
            const totalComm =
                order.total_commission_amount !== undefined && order.total_commission_amount !== null
                    ? Number(order.total_commission_amount)
                    : Number(order.commission_amount || 0) + Number(order.secondary_commission_amount || 0);
            metrics.push({ label: 'STAFF', value: staffNames.join(' & '), color: '#1e293b' });
            metrics.push({ label: 'COMMISSION', value: fmtMoney(totalComm), color: '#075b3e' });
        }

        const colW = contentWidth / metrics.length;
        metrics.forEach((m, idx) => {
            const mx = padX + idx * colW + 16;
            ctx.textAlign = 'left';
            ctx.textBaseline = 'alphabetic';
            ctx.font = 'bold 11px Arial, Helvetica, sans-serif';
            ctx.fillStyle = '#64748b';
            ctx.fillText(m.label, mx, y + 32);

            ctx.font = 'bold 16px Arial, Helvetica, sans-serif';
            ctx.fillStyle = m.color;
            ctx.fillText(m.value, mx, y + 60, colW - 20);
        });

        y += boxH + 22;
    } else {
        if (Number(order.order_discount || 0) > 0) {
            ctx.textBaseline = 'middle';
            ctx.font = '600 14px Arial, Helvetica, sans-serif';
            ctx.fillStyle = '#4b5563';
            ctx.textAlign = 'left';
            ctx.fillText('ORDER DISCOUNT', padX + 14, y + 12);
            ctx.textAlign = 'right';
            ctx.fillText(`-${fmtMoney(order.order_discount)}`, width - padX - 14, y + 12);
            y += 30;
        }

        if (Number(order.shipping_fee || 0) > 0) {
            ctx.textBaseline = 'middle';
            ctx.font = '600 14px Arial, Helvetica, sans-serif';
            ctx.fillStyle = '#4b5563';
            ctx.textAlign = 'left';
            ctx.fillText('SHIPPING FEE', padX + 14, y + 12);
            ctx.textAlign = 'right';
            ctx.fillText(fmtMoney(order.shipping_fee), width - padX - 14, y + 12);
            y += 30;
        }

        ctx.textBaseline = 'middle';
        ctx.font = 'bold 16px Arial, Helvetica, sans-serif';
        ctx.fillStyle = '#1e2d3d';
        ctx.textAlign = 'left';
        ctx.fillText('TOTAL', padX + 14, y + 16);
        ctx.textAlign = 'right';
        ctx.fillText(fmtMoney(order.net_total), width - padX - 14, y + 16);
        y += 40;
    }

    // Bottom thick rule
    ctx.fillStyle = '#1e2d3d';
    ctx.fillRect(padX, y, contentWidth, 2);

    const safeName = String(order.customer_name || 'Customer')
        .replace(/[\/\\:*?"<>|]/g, '')
        .trim()
        .replace(/\s+/g, '_');
    const prefix = isAdmin ? 'AdminInvoice' : 'CustomerInvoice';
    const fileName = `${prefix}-Order-${order.id}-${safeName || 'Customer'}.png`;

    return new Promise((resolve) => {
        canvas.toBlob((blob) => {
            if (!blob) {
                resolve();
                return;
            }
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = fileName;
            document.body.appendChild(a);
            a.click();
            a.remove();
            setTimeout(() => URL.revokeObjectURL(url), 1000);
            resolve();
        }, 'image/png');
    });
}
