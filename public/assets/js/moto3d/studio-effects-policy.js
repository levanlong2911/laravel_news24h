/** Versioned, bounded visual options. Old catalog documents deliberately opt into no effects. */
export function studioEffects(defaults, overrides = null) {
    if (defaults == null) {
        if (overrides != null) throw new Error('Catalog đã ghim chưa hỗ trợ bloom/vignette.');
        return null;
    }
    const schema = { bloom: { enabled: 'boolean', strength: [0, 2], threshold: [0, 10], radius: [0.5, 6] },
        vignette: { enabled: 'boolean', strength: [0, 0.8] } };
    for (const source of [defaults, overrides]) {
        if (source == null) continue;
        if (typeof source !== 'object' || Array.isArray(source)) throw new Error('Hậu kỳ phải là cấu hình có cấu trúc.');
        for (const [group, values] of Object.entries(source)) {
            if (!Object.hasOwn(schema, group) || !values || typeof values !== 'object' || Array.isArray(values)) throw new Error(`Nhóm hậu kỳ không hợp lệ: ${group}.`);
            for (const [key, value] of Object.entries(values)) {
                const rule = schema[group][key];
                if (!Object.hasOwn(schema[group], key) || (rule === 'boolean' ? typeof value !== 'boolean' : typeof value !== 'number' || !Number.isFinite(value) || value < rule[0] || value > rule[1])) {
                    throw new Error(`Thông số hậu kỳ ${group}.${key} không hợp lệ.`);
                }
            }
        }
    }
    const result = Object.fromEntries(Object.keys(schema).map((group) => [group, { ...defaults[group], ...overrides?.[group] }]));
    for (const [group, fields] of Object.entries(schema)) for (const key of Object.keys(fields)) {
        if (result[group][key] === undefined) throw new Error(`Thiếu thông số hậu kỳ ${group}.${key}.`);
    }
    return result;
}

export function effectsEnabled(policy) {
    return !!policy && ((policy.bloom.enabled && policy.bloom.strength > 0) || (policy.vignette.enabled && policy.vignette.strength > 0));
}
