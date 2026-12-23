import { Check } from 'lucide-react';

import { InputError } from '@/components/shared/input-error';

import { cn } from '@/utils/cn';
import { formatMoney } from '@/utils/format';

/**
 * Plan cards with the ways to start: the free trial, a paid subscription (only where the platform has set a price; no
 * amount is ever invented) or, for Enterprise, a conversation with the platform team.
 */
export function PlanPicker({ plans, frequencies, trialDays, value, onChange, errors = {}, trialAvailable = true }) {
    const selected = plans.find((p) => p.code === value.plan);
    const priced = (plan) => frequencies.filter((f) => plan.prices[f.value] !== null);

    const choose = (plan) => {
        const option = plan.customCapacity
            ? 'custom'
            : value.option === 'paid' && priced(plan).length > 0
              ? 'paid'
              : trialAvailable
                ? 'trial'
                : 'paid';
        onChange({ plan: plan.code, option, frequency: option === 'paid' ? (priced(plan)[0]?.value ?? '') : '' });
    };

    return (
        <div className="space-y-5">
            <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-4">
                {plans.map((plan) => {
                    const active = plan.code === value.plan;

                    return (
                        <button
                            key={plan.code}
                            type="button"
                            onClick={() => choose(plan)}
                            aria-pressed={active}
                            className={cn(
                                'flex flex-col rounded-2xl border bg-card p-4 text-left transition hover:border-primary',
                                active && 'border-primary ring-2 ring-primary/30',
                            )}
                        >
                            <span className="flex items-center justify-between gap-2">
                                <span className="font-semibold">{plan.name}</span>
                                {active && <Check className="size-4 text-primary" />}
                            </span>
                            <span className="mt-1 text-xs text-muted-foreground">
                                {plan.customCapacity
                                    ? 'Custom student capacity'
                                    : `Up to ${plan.baseStudentCapacity?.toLocaleString()} students`}
                            </span>
                            <span className="mt-3 text-xs font-medium">
                                {plan.customCapacity
                                    ? 'Price agreed with you'
                                    : plan.prices.monthly
                                      ? `${formatMoney(plan.prices.monthly.amount, plan.prices.monthly.currency)} / month`
                                      : 'Pricing not published yet'}
                            </span>
                            <ul className="mt-3 space-y-1 text-xs text-muted-foreground">
                                {plan.features.slice(0, 5).map((feature) => (
                                    <li key={feature.key}>• {feature.label}</li>
                                ))}
                                {plan.features.length > 5 && <li>+ {plan.features.length - 5} more</li>}
                            </ul>
                        </button>
                    );
                })}
            </div>
            <InputError message={errors.plan} />

            {selected && !selected.customCapacity && (
                <fieldset className="space-y-3">
                    <legend className="text-sm font-medium">How would you like to start?</legend>
                    <label
                        className={cn(
                            'flex cursor-pointer gap-3 rounded-xl border p-3',
                            value.option === 'trial' && 'border-primary bg-accent',
                            !trialAvailable && 'cursor-not-allowed opacity-60',
                        )}
                    >
                        <input
                            type="radio"
                            name="plan_option"
                            className="mt-0.5 accent-[var(--primary)]"
                            disabled={!trialAvailable}
                            checked={value.option === 'trial'}
                            onChange={() => onChange({ ...value, option: 'trial', frequency: '' })}
                        />
                        <span>
                            <span className="block text-sm font-medium">Free {trialDays}-day trial</span>
                            <span className="text-xs text-muted-foreground">
                                {trialAvailable
                                    ? `All ${selected.name} features, no payment needed. One trial per school.`
                                    : 'A free trial is not available here.'}
                            </span>
                        </span>
                    </label>
                    <label
                        className={cn(
                            'flex cursor-pointer gap-3 rounded-xl border p-3',
                            value.option === 'paid' && 'border-primary bg-accent',
                            priced(selected).length === 0 && 'cursor-not-allowed opacity-60',
                        )}
                    >
                        <input
                            type="radio"
                            name="plan_option"
                            className="mt-0.5 accent-[var(--primary)]"
                            disabled={priced(selected).length === 0}
                            checked={value.option === 'paid'}
                            onChange={() => onChange({ ...value, option: 'paid', frequency: priced(selected)[0]?.value ?? '' })}
                        />
                        <span className="min-w-0 flex-1">
                            <span className="block text-sm font-medium">Subscribe now</span>
                            <span className="text-xs text-muted-foreground">
                                {priced(selected).length === 0
                                    ? 'Paid subscriptions open once pricing is published.'
                                    : 'Pay securely with Paystack or Flutterwave. The plan starts when the provider confirms your payment.'}
                            </span>
                            {value.option === 'paid' && priced(selected).length > 0 && (
                                <select
                                    aria-label="Billing frequency"
                                    className="field mt-2"
                                    value={value.frequency}
                                    onChange={(event) => onChange({ ...value, frequency: event.target.value })}
                                >
                                    {priced(selected).map((f) => {
                                        const price = selected.prices[f.value];

                                        return (
                                            <option key={f.value} value={f.value}>
                                                {f.label}: {price ? formatMoney(price.amount, price.currency) : ''}
                                            </option>
                                        );
                                    })}
                                </select>
                            )}
                        </span>
                    </label>
                </fieldset>
            )}
            {selected?.customCapacity && (
                <p className="rounded-xl bg-accent p-3 text-xs text-muted-foreground">
                    {selected.name} is arranged with our team: we agree capacity and price with you. Choose it and we will be in touch.
                </p>
            )}
            <InputError message={errors.plan_option ?? errors.option ?? errors.billing_frequency ?? errors.frequency} />
        </div>
    );
}
