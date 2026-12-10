import { ArrowRight, ArrowRightLeft } from 'lucide-react';
import { useResidentTheme } from '@/Layouts/ResidentLayout';
import type { PublicConcern } from '@/Types';

type Props = {
    concern: Pick<PublicConcern, 'category' | 'category_rerouted' | 'original_category' | 'category_realignment_reason'>;
    compact?: boolean;
};

export default function ConcernCategoryRoutingNotice({ concern, compact = false }: Props) {
    const theme = useResidentTheme();

    if (!concern.category_rerouted) {
        return null;
    }

    return (
        <div
            aria-label="Category routing update"
            className={`min-w-0 rounded-2xl border ${theme.badgeBorder} ${theme.accentSurface} ${compact ? 'p-3' : 'p-4'}`}
        >
            <p className={`flex items-center gap-2 text-xs font-black ${theme.primaryText}`}>
                <ArrowRightLeft className="h-4 w-4 shrink-0" aria-hidden="true" />
                Category rerouted
            </p>
            <p className={`mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 break-words text-xs font-bold ${theme.textMain}`}>
                {concern.original_category && (
                    <>
                        <span><span className="sr-only">Originally selected: </span>{concern.original_category}</span>
                        <ArrowRight className="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
                    </>
                )}
                <span><span className="sr-only">Rerouted to: </span>{concern.category}</span>
            </p>
            {!compact && (
                <p className={`mt-2 break-words text-xs font-medium leading-relaxed ${theme.textMuted}`}>
                    {concern.category_realignment_reason || 'Your report was rerouted based on the incident details.'}
                </p>
            )}
        </div>
    );
}
