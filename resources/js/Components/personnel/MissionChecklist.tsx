import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { AlertCircle, Check } from 'lucide-react';
import { cn } from '@/Lib/utils';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { Textarea } from '@/Components/ui/textarea';
import type { MissionStatus, PersonnelChecklistItem } from '@/Types';

type Props = {
    missionId: string;
    items: PersonnelChecklistItem[];
    status: MissionStatus;
    assignmentAcknowledged: boolean;
    basePath: 'admin' | 'personnel';
    canAddPolicyStep?: boolean;
    readonly?: boolean;
};

export default function MissionChecklist({
    missionId,
    items,
    status,
    assignmentAcknowledged,
    basePath,
    canAddPolicyStep = false,
    readonly = false,
}: Props) {
    const [prerequisiteNotice, setPrerequisiteNotice] = useState<string | null>(null);
    const {
        data,
        setData,
        post,
        processing,
        errors,
        reset,
    } = useForm({ description: '', policy_reference: '' });

    const toggle = (itemId: string) => {
        if (readonly) return;
        if (!assignmentAcknowledged) {
            setPrerequisiteNotice('Acknowledge the mission before updating this checklist.');
            return;
        }
        if (status !== 'in_progress') {
            setPrerequisiteNotice('Select Start work before updating this checklist.');
            return;
        }

        setPrerequisiteNotice(null);
        router.patch(
            `/personnel/missions/${missionId}/checklist`,
            { item_id: itemId },
            { preserveScroll: true },
        );
    };

    const addPolicyStep = (event: React.FormEvent) => {
        event.preventDefault();
        post(`/${basePath}/missions/${missionId}/checklist-items`, {
            preserveScroll: true,
            onSuccess: () => reset(),
        });
    };

    return (
        <div className="flex h-full min-w-0 flex-col gap-3">
            <div role="note" className="flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2.5 text-xs leading-relaxed text-amber-900">
                <AlertCircle className="mt-0.5 h-4 w-4 shrink-0 text-amber-600" />
                <p>These checklist steps are prescriptive guidance. Use your professional judgment based on conditions in the field and follow applicable safety protocols.</p>
            </div>
            {prerequisiteNotice && (
                <div role="alert" className="flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-bold text-amber-900">
                    <AlertCircle className="h-4 w-4 shrink-0 text-amber-600" />
                    {prerequisiteNotice}
                </div>
            )}
            <ul aria-label="Field checklist steps" className="flex flex-1 flex-col gap-3">
                {items.map((item) => (
                    <li key={item.id} className="flex flex-1">
                        <button
                            type="button"
                            aria-pressed={item.done}
                            disabled={readonly}
                            onClick={() => toggle(item.id)}
                            className={cn(
                                'flex h-full min-w-0 w-full items-center gap-3 rounded-2xl border p-3 text-left text-xs font-black transition-all shadow-2xs cursor-pointer sm:p-4',
                                item.done
                                    ? 'border-emerald-200 bg-emerald-50/70 text-emerald-950 shadow-none'
                                    : 'border-slate-200/80 bg-white hover:border-blue-400 hover:bg-slate-50 text-slate-900',
                                readonly && 'cursor-default opacity-80',
                            )}
                        >
                            <span
                                className={cn(
                                    'flex h-5 w-5 shrink-0 items-center justify-center rounded-xl border transition-colors shadow-2xs',
                                    item.done ? 'border-emerald-600 bg-emerald-600 text-white' : 'border-slate-300 bg-white',
                                )}
                            >
                                {item.done && <Check className="h-3 w-3 stroke-[3]" />}
                            </span>
                            <span className={cn('min-w-0 flex-1 whitespace-pre-line [overflow-wrap:anywhere] leading-relaxed', item.done && 'text-emerald-950/60 line-through font-bold')}>
                                <span>{item.label}</span>
                                <span className="mt-2 flex flex-wrap items-center gap-2">
                                    <Badge variant="outline" className={item.source === 'barangay_policy'
                                        ? 'border-violet-200 bg-violet-50 text-violet-800'
                                        : 'border-blue-200 bg-blue-50 text-blue-800'}>
                                        {item.source === 'barangay_policy' ? 'Barangay policy step' : 'Suggested step'}
                                    </Badge>
                                    {item.policy_reference && (
                                        <span className="text-[10px] font-semibold text-slate-500">
                                            Policy reference: {item.policy_reference}
                                        </span>
                                    )}
                                    {item.created_by_name && (
                                        <span className="text-[10px] font-semibold text-slate-500">
                                            Added by {item.created_by_name}
                                        </span>
                                    )}
                                </span>
                            </span>
                        </button>
                    </li>
                ))}
            </ul>

            {canAddPolicyStep && (
                <form onSubmit={addPolicyStep} className="space-y-3 rounded-2xl border border-violet-200 bg-violet-50/50 p-4">
                    <div>
                        <h4 className="text-xs font-black text-violet-950">Add a barangay policy action</h4>
                        <p className="mt-1 text-[11px] leading-relaxed text-violet-900/80">
                            These steps add to the suggested checklist. Add only actions approved for this mission.
                        </p>
                    </div>
                    <label className="block space-y-1.5 text-xs font-bold text-slate-700">
                        Action
                        <Textarea
                            value={data.description}
                            onChange={(event) => setData('description', event.target.value)}
                            required
                            minLength={3}
                            maxLength={500}
                            rows={2}
                            placeholder="Describe the additional action to complete."
                            className="resize-y rounded-xl bg-white text-xs"
                        />
                        {errors.description && <span role="alert" className="block text-red-600">{errors.description}</span>}
                    </label>
                    <label className="block space-y-1.5 text-xs font-bold text-slate-700">
                        Barangay policy reference (optional)
                        <Input
                            value={data.policy_reference}
                            onChange={(event) => setData('policy_reference', event.target.value)}
                            maxLength={160}
                            placeholder="Policy, memo, or procedure title"
                            className="h-10 rounded-xl bg-white text-xs"
                        />
                        {errors.policy_reference && <span role="alert" className="block text-red-600">{errors.policy_reference}</span>}
                    </label>
                    <Button type="submit" disabled={processing || data.description.trim().length < 3} className="h-9 rounded-xl bg-violet-700 px-4 text-xs font-black text-white hover:bg-violet-800">
                        {processing ? 'Adding action…' : 'Add policy action'}
                    </Button>
                </form>
            )}
        </div>
    );
}
