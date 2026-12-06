import { Head, Link, useForm } from '@inertiajs/react';
import { ShieldAlert, Sparkles, X } from 'lucide-react';
import { useEffect } from 'react';
import MapPinPicker from '@/Components/maps/MapPinPicker';
import ConcernPhotoPicker from '@/Components/resident/ConcernPhotoPicker';
import PageHeader from '@/Components/shared/PageHeader';
import { Button } from '@/Components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import UserAvatar from '@/Components/shared/UserAvatar';
import { useAuth } from '@/Hooks/usePageProps';
import ResidentLayout from '@/Layouts/ResidentLayout';
import { TAMBO_BOUNDS, TAMBO_CENTER } from '@/Lib/mapUtils';
import { useResidentTheme } from '@/Layouts/ResidentLayout';

interface Props {
    categories?: { value: string; label: string; description?: string; force_private?: boolean }[];
    initialConcern?: { id: string; title: string; description: string; category_id: string; force_private: boolean; lat: number; lng: number; existing_photo_count?: number };
    mapCenter?: [number, number];
    barangayBounds?: [[number, number], [number, number]];
    modal?: boolean;
    onClose?: () => void;
}

export default function New({ categories = [], initialConcern, mapCenter = TAMBO_CENTER, barangayBounds, modal = false, onClose }: Props) {
    const theme = useResidentTheme();
    const { user } = useAuth();
    const isMinor = user?.is_minor ?? false;
    const reporterName = [user?.first_name, user?.last_name, user?.name_extension].filter(Boolean).join(' ') || 'Resident';

    const defaultLat = mapCenter && mapCenter[0] ? mapCenter[0] : TAMBO_CENTER[0];
    const defaultLng = mapCenter && mapCenter[1] ? mapCenter[1] : TAMBO_CENTER[1];

    const { data, setData, post, processing, errors, progress, clearErrors } = useForm({
        _method: initialConcern ? 'PUT' : 'POST',
        title: initialConcern?.title ?? '',
        description: initialConcern?.description ?? '',
        category_id: initialConcern?.category_id ?? '',
        lat: initialConcern?.lat ?? defaultLat,
        lng: initialConcern?.lng ?? defaultLng,
        images: [] as File[],
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        post(initialConcern ? `/concerns/${initialConcern.id}` : '/concerns', {
            forceFormData: data.images.length > 0,
            onSuccess: () => onClose?.(),
        });
    };

    const selectedCategory = categories.find(category => category.value === data.category_id);
    useEffect(() => {
        if (!modal) return;

        const previousOverflow = document.body.style.overflow;
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && !processing) onClose?.();
        };

        document.body.style.overflow = 'hidden';
        window.addEventListener('keydown', closeOnEscape);
        return () => {
            document.body.style.overflow = previousOverflow;
            window.removeEventListener('keydown', closeOnEscape);
        };
    }, [modal, onClose, processing]);

    const pageContent = (
        <>
            <Head title={initialConcern ? 'Edit Concern' : 'Report a Concern'} />
            
            <div className={`w-full ${modal ? 'md:flex md:min-h-0 md:flex-1 md:flex-col' : 'space-y-6 pb-2 pt-8 sm:pt-10'}`}>
                {!modal && (
                    <PageHeader
                        title={initialConcern ? 'Edit Your Report' : 'Report a Community Issue'}
                        description="Tell us what happened and where. We suggest a category, and barangay staff review every report."
                    />
                )}

                <div role="note" className={`mb-4 rounded-2xl border ${theme.badgeBorder} ${theme.badgeBg} ${theme.textMain} ${modal ? 'p-3 text-xs leading-relaxed' : 'p-4 text-sm'}`}>
                    Concerns are reviewed by barangay staff.
                </div>
                {isMinor && (
                    <div className={`${modal ? 'mb-2 gap-2 rounded-xl p-2.5 text-[10px]' : 'mb-6 gap-3 rounded-2xl p-5 text-xs'} flex items-start border ${theme.badgeBorder} ${theme.badgeBg} font-bold shadow-2xs`}>
                        <ShieldAlert className={`${modal ? 'h-4 w-4' : 'h-5 w-5'} mt-0.5 shrink-0 ${theme.primaryText}`} />
                        <p className={`leading-relaxed ${theme.textMain}`}>
                            <strong>For younger residents:</strong> You can report public issues such as road damage or garbage. Private family-safety and noise disputes must be reported by a parent or guardian.
                        </p>
                    </div>
                )}

                <form onSubmit={submit} className={modal
                    ? 'grid grid-cols-1 gap-3 md:min-h-0 md:flex-1 md:grid-cols-2 md:grid-rows-[minmax(0,1fr)_auto]'
                    : 'grid gap-6 2xl:grid-cols-2'} noValidate>
                    <Card className={`${modal ? 'flex flex-col' : ''} min-h-0 shadow-2xs ${theme.cardBorder} ${theme.cardBg} rounded-3xl overflow-hidden`}>
                        <CardHeader className={`border-b ${theme.dividerColor} ${modal ? 'p-3 pb-2 sm:px-4' : 'pb-5'}`}>
                            {modal ? (
                                <div className="flex items-center gap-3">
                                    <UserAvatar
                                        src={user?.profile_photo_url}
                                        name={reporterName}
                                        fallback="R"
                                        className={`h-10 w-10 shrink-0 rounded-full text-sm font-black ${theme.accentSurface} ${theme.primaryText}`}
                                    />
                                    <div className="min-w-0">
                                        <CardTitle className="truncate text-sm font-black" id="details-heading">{reporterName}</CardTitle>
                                        <p className={`mt-0.5 text-xs ${theme.textMuted}`}>Posting to your barangay community</p>
                                    </div>
                                </div>
                            ) : (
                                <CardTitle className="text-sm font-black uppercase tracking-wider" id="details-heading">Incident Details</CardTitle>
                            )}
                        </CardHeader>
                        <CardContent className={modal ? 'grid grid-cols-1 gap-4 p-4 sm:grid-cols-2 sm:gap-x-4 sm:gap-y-4 sm:p-5 md:min-h-0 md:flex-1 md:content-start md:gap-y-3 md:overflow-y-auto md:p-4' : 'space-y-5 p-6 sm:p-8'} aria-labelledby="details-heading">
                            <div className={modal ? 'col-span-1 min-w-0 space-y-2 sm:col-span-2' : 'space-y-2'}>
                                <Label htmlFor="description">{modal ? "What's happening in your neighborhood?" : 'Detailed Description'} <span aria-hidden="true" className="text-red-500">*</span></Label>
                                <Textarea
                                    id="description"
                                    value={data.description}
                                    onChange={(e) => setData('description', e.target.value)}
                                    placeholder={modal ? 'Describe what happened, where it is, and when you noticed it.' : 'Describe what happened, how serious it is, and when you noticed it...'}
                                    required
                                    rows={modal ? 4 : 5}
                                    className={`resize-none ${theme.inputBg} rounded-2xl text-sm ${modal ? 'min-h-28 p-3' : 'p-4'}`}
                                />
                                {errors.description && <p id="description-error" role="alert" className="text-xs font-medium text-destructive">{errors.description}</p>}
                            </div>

                            <div className={modal ? 'col-span-1 min-w-0 space-y-1' : 'space-y-2'}>
                                <Label htmlFor="title">{modal ? 'Short title' : 'Issue Title'} <span aria-hidden="true" className="text-red-500">*</span></Label>
                                <Input
                                    id="title"
                                    value={data.title}
                                    onChange={(e) => setData('title', e.target.value)}
                                    placeholder={modal ? 'e.g. Clogged drain' : 'e.g. Clogged drainage on Mabini St.'}
                                    required
                                    className={`${theme.inputBg} h-11 rounded-2xl text-sm`}
                                />
                                {errors.title && <p id="title-error" role="alert" className="text-xs font-medium text-destructive">{errors.title}</p>}
                            </div>

                            <div className={modal ? 'col-span-1 min-w-0 space-y-1' : 'space-y-2'}>
                                <Label htmlFor="category_id">{modal ? 'Issue type' : 'Category'} <span aria-hidden="true" className="text-red-500">*</span></Label>
                                <select
                                    id="category_id"
                                    value={data.category_id}
                                    onChange={(e) => setData('category_id', e.target.value)}
                                    className={`flex h-11 w-full rounded-2xl border ${theme.cardBorder} ${theme.inputBg} px-3 py-2.5 text-sm font-semibold shadow-2xs focus-visible:outline-none focus-visible:ring-2 ${theme.focusRing} cursor-pointer`}
                                    required
                                >
                                    <option value="">{modal ? 'Choose an issue type' : 'Choose a category'}</option>
                                    {categories.map((c) => {
                                        if (isMinor && (c.value === 'vawc' || c.value === 'noise')) {
                                            return null;
                                        }
                                        return (
                                            <option key={c.value} value={c.value}>
                                                {c.label}
                                            </option>
                                        );
                                    })}
                                </select>
                                {errors.category_id && <p id="category-error" role="alert" className="text-xs font-medium text-destructive">{errors.category_id}</p>}
                            </div>

                            <div className={`${modal ? 'col-span-1 sm:col-span-2' : ''} space-y-3`}>
                                {selectedCategory?.description && (
                                    <p className={`text-xs italic leading-relaxed ${theme.textMuted}`}>
                                        <span className="not-italic font-semibold">Examples: </span>{selectedCategory.description}
                                    </p>
                                )}
                                <div className={`flex items-start gap-2.5 rounded-xl border ${theme.cardBorder} ${theme.accentSurface} p-3`}>
                                    <Sparkles className={`mt-0.5 h-4 w-4 shrink-0 ${theme.primaryText}`} aria-hidden="true" />
                                    <p className={`text-xs leading-relaxed ${theme.textMuted}`}>
                                        <span className={`font-bold ${theme.textMain}`}>Category check. </span>
                                        After you send the report, AI checks whether this category fits and may suggest a change. Barangay staff review every report. Sensitive reports stay private and are handled by authorized staff.
                                    </p>
                                </div>
                            </div>

                            <div className={modal ? 'col-span-1 min-w-0 space-y-2 sm:col-span-2' : 'space-y-2'}>
                                <ConcernPhotoPicker files={data.images} existingCount={initialConcern?.existing_photo_count ?? 0} disabled={processing}
                                    error={Object.entries(errors).filter(([field]) => field === 'images' || field.startsWith('images.')).map(([, message]) => message).join(' ')}
                                    onChange={images => {
                                        setData('images', images);
                                        const photoErrors = Object.keys(errors).filter(field => field === 'images' || field.startsWith('images.')) as (keyof typeof data)[];
                                        if (photoErrors.length) clearErrors(...photoErrors);
                                    }} />
                            </div>
                        </CardContent>
                    </Card>

                    {/* LOCATION CARD */}
                    <Card className={`flex min-h-0 flex-col shadow-2xs ${theme.cardBorder} ${theme.cardBg} rounded-3xl overflow-hidden`}>
                        <CardHeader className={`border-b ${theme.dividerColor} ${modal ? 'p-3 pb-2 sm:px-4' : 'pb-5'}`}>
                            <CardTitle className="text-sm font-black uppercase tracking-wider" id="location-heading">{modal ? 'Pin the location' : 'Precise Map Location'}</CardTitle>
                        </CardHeader>
                        <CardContent className={modal ? 'p-3 sm:p-4 md:flex md:min-h-0 md:flex-1 md:flex-col md:p-3' : 'p-6 sm:p-8'} aria-labelledby="location-heading">
                            {modal && <p className={`mb-3 text-xs ${theme.textMuted}`}>Move the pin to where the issue happened.</p>}
                            <div className={modal ? 'md:min-h-0 md:flex-1' : ''}>
                                <MapPinPicker
                                    center={[defaultLat, defaultLng]}
                                    position={[data.lat, data.lng]}
                                    bounds={barangayBounds ?? TAMBO_BOUNDS}
                                    onPositionChange={(lat, lng) => {
                                        setData('lat', lat);
                                        setData('lng', lng);
                                    }}
                                    className={modal ? 'h-56 rounded-2xl overflow-hidden sm:h-64 md:h-full' : 'h-80 sm:h-96 rounded-2xl overflow-hidden'}
                                    compact={modal}
                                />
                            </div>
                            {errors.lat && <p id="location-error" role="alert" className="mt-3 text-xs font-medium text-destructive">{errors.lat}</p>}
                        </CardContent>
                    </Card>

                    {/* SUBMIT SECTION */}
                    <div className={`flex ${modal
                        ? `sticky bottom-0 z-10 -mx-3 flex-row gap-2 border-t ${theme.dividerColor} ${theme.cardBg} p-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] backdrop-blur sm:-mx-6 sm:px-6 md:static md:col-span-2 md:mx-0 md:justify-end md:border-0 md:bg-transparent md:p-0 md:backdrop-blur-none`
                        : 'flex-col gap-3 pt-2 sm:flex-row lg:col-span-2'}`}>
                        <Button 
                            type="submit" 
                            className={`${modal ? 'min-w-0 flex-1 px-3 text-xs sm:flex-none sm:px-5' : 'w-full py-3.5 sm:w-auto px-8'} ${theme.primaryBg} ${theme.primaryHover} text-white font-black shadow-sm cursor-pointer rounded-2xl h-11 sm:h-12`}
                            disabled={processing}
                        >
                            {processing
                                ? progress && data.images.length > 0
                                    ? `Uploading photos (${progress.percentage}%)`
                                    : 'Sending report...'
                                : initialConcern ? 'Save changes' : 'Send report'}
                        </Button>
                        {modal ? (
                            <Button type="button" variant="outline" className={`font-black text-xs cursor-pointer rounded-2xl h-11 sm:h-12 ${modal ? 'px-5 sm:px-8' : 'w-full py-3.5 sm:w-auto px-8'}`} onClick={onClose} disabled={processing}>
                                Cancel
                            </Button>
                        ) : (
                            <Button type="button" variant="outline" className="w-full sm:w-auto font-black text-xs py-3.5 cursor-pointer rounded-2xl px-8 h-12" asChild>
                                <Link href="/feed">Cancel</Link>
                            </Button>
                        )}
                    </div>
                </form>
            </div>
        </>
    );

    if (!modal) return <ResidentLayout wide>{pageContent}</ResidentLayout>;

    return (
        <div
            className="fixed inset-0 z-[90] flex items-end justify-center bg-slate-950/45 p-0 backdrop-blur-md sm:items-center sm:p-4"
            onMouseDown={(event) => {
                if (event.target === event.currentTarget && !processing) onClose?.();
            }}
        >
            <section
                role="dialog"
                aria-modal="true"
                aria-label="Create a community post"
                className={`flex h-[100dvh] w-full max-w-6xl flex-col overflow-hidden border shadow-2xl sm:h-[min(94dvh,56rem)] sm:rounded-3xl ${theme.cardBorder} ${theme.cardBg}`}
            >
                <div className={`flex shrink-0 items-center justify-between border-b px-4 py-3 sm:px-6 ${theme.dividerColor}`}>
                    <p className={`text-sm font-black ${theme.textMain}`}>Create a community post</p>
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={processing}
                        aria-label="Close concern form"
                        className={`flex h-9 w-9 items-center justify-center rounded-xl ${theme.textMuted} ${theme.hoverBg}`}
                    >
                        <X className="h-4 w-4" />
                    </button>
                </div>
                <div className="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain px-3 py-2 sm:px-6 sm:py-4 md:overflow-hidden">
                    {pageContent}
                </div>
            </section>
        </div>
    );
}
