import { Check } from 'lucide-react';
import { cn } from '@/Lib/utils';

export type CompactStep = {
    key: string;
    label: string;
    at?: string;
    state: 'done' | 'current' | 'upcoming';
};

type Props = {
    steps: CompactStep[];
};

export default function CompactMissionStatus({ steps }: Props) {
    return (
        <ol aria-label="Mission execution progress" className="grid sm:grid-cols-5 sm:gap-2">
            {steps.map((step, index) => (
                <li
                    key={step.key}
                    aria-current={step.state === 'current' ? 'step' : undefined}
                    className="relative flex min-h-16 gap-3 pb-3 last:pb-0 sm:min-h-0 sm:flex-col sm:items-center sm:gap-3 sm:pb-0"
                >
                    {index < steps.length - 1 && (
                        <span
                            aria-hidden="true"
                            className={cn(
                                'absolute bottom-[-12px] left-[11px] top-8 w-0.5 sm:bottom-auto sm:left-[calc(50%+12px)] sm:right-[calc(-50%+12px)] sm:top-3 sm:h-0.5 sm:w-auto',
                                step.state === 'done' ? 'bg-emerald-300' : 'bg-slate-200',
                            )}
                        />
                    )}
                    <span
                        className={cn(
                            'relative z-10 flex h-6 w-6 shrink-0 items-center justify-center rounded-full border-2 bg-white',
                            step.state === 'done' && 'border-emerald-600 bg-emerald-600 text-white',
                            step.state === 'current' && 'border-blue-600 ring-4 ring-blue-100',
                            step.state === 'upcoming' && 'border-slate-300',
                        )}
                    >
                        {step.state === 'done' && <Check className="h-3.5 w-3.5 stroke-[3]" />}
                        {step.state === 'current' && <span className="h-2 w-2 rounded-full bg-blue-600" />}
                    </span>
                    <span className="min-w-0 pt-0.5 text-left sm:pt-0 sm:text-center">
                        <span
                            className={cn(
                                'block text-xs font-bold',
                                step.state === 'done' && 'text-slate-900',
                                step.state === 'current' && 'text-blue-800',
                                step.state === 'upcoming' && 'text-slate-400',
                            )}
                        >
                            {step.label}
                        </span>
                        {step.at && <span className="mt-1 block text-[10px] font-mono font-semibold text-slate-500">{step.at}</span>}
                    </span>
                </li>
            ))}
        </ol>
    );
}