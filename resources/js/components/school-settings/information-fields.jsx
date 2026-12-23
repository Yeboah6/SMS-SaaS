import { CheckboxGroup, SelectField, TextField } from '@/components/forms/fields';

/** School information: identity, type and levels, ownership, location and official contacts. */
export function InformationFields({ data, set, errors, options }) {
    const ghana = data.country.toUpperCase() === 'GH';

    return (
        <div className="space-y-5">
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="name"
                    label="School name"
                    required
                    maxLength={160}
                    value={data.name}
                    onChange={(v) => set('name', v)}
                    error={errors.name}
                    className="md:col-span-2"
                />
                <SelectField
                    id="category"
                    label="School type"
                    required
                    placeholder="Choose…"
                    value={data.category}
                    onChange={(v) => set('category', v)}
                    options={options.categories}
                    error={errors.category}
                />
                <SelectField
                    id="ownership"
                    label="Ownership"
                    required
                    value={data.ownership}
                    onChange={(v) => set('ownership', v)}
                    options={options.ownership}
                    error={errors.ownership}
                />
            </div>
            <CheckboxGroup
                id="education_levels"
                label="Education levels offered"
                hint="Choose every level the school teaches."
                options={options.levels}
                value={data.education_levels}
                onChange={(v) => set('education_levels', v)}
                error={errors.education_levels ?? errors['education_levels.0']}
            />
            <div className="grid gap-4 md:grid-cols-2">
                <TextField
                    id="country"
                    label="Country (ISO code)"
                    required
                    maxLength={2}
                    value={data.country}
                    onChange={(v) => set('country', v.toUpperCase())}
                    error={errors.country}
                />
                {ghana ? (
                    <SelectField
                        id="region"
                        label="Region"
                        required
                        placeholder="Choose…"
                        value={data.region}
                        onChange={(v) => set('region', v)}
                        options={options.regions.map((r) => ({ value: r, label: r }))}
                        error={errors.region}
                    />
                ) : (
                    <TextField
                        id="region"
                        label="Region / state"
                        required
                        maxLength={100}
                        value={data.region}
                        onChange={(v) => set('region', v)}
                        error={errors.region}
                    />
                )}
                <TextField
                    id="district"
                    label="District"
                    required
                    maxLength={100}
                    value={data.district}
                    onChange={(v) => set('district', v)}
                    error={errors.district}
                />
                <TextField
                    id="city"
                    label="Town / city"
                    required
                    maxLength={100}
                    value={data.city}
                    onChange={(v) => set('city', v)}
                    error={errors.city}
                />
                <TextField
                    id="address_line"
                    label="Physical address"
                    required
                    maxLength={255}
                    value={data.address_line}
                    onChange={(v) => set('address_line', v)}
                    error={errors.address_line}
                    className="md:col-span-2"
                />
                <TextField
                    id="phone"
                    label="Contact telephone"
                    required
                    type="tel"
                    maxLength={32}
                    placeholder="+233…"
                    value={data.phone}
                    onChange={(v) => set('phone', v)}
                    error={errors.phone}
                />
                <TextField
                    id="email"
                    label="Official school email"
                    required
                    type="email"
                    maxLength={255}
                    value={data.email}
                    onChange={(v) => set('email', v)}
                    error={errors.email}
                />
                <TextField
                    id="website"
                    label="Website"
                    optional
                    type="url"
                    maxLength={255}
                    placeholder="https://"
                    value={data.website}
                    onChange={(v) => set('website', v)}
                    error={errors.website}
                    className="md:col-span-2"
                />
            </div>
        </div>
    );
}
