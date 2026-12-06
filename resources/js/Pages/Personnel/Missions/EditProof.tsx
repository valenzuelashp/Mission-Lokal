import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Image, Save } from 'lucide-react';
import { FormEvent } from 'react';
import { Badge } from '@/Components/ui/badge';
import { Button } from '@/Components/ui/button';
import { Card, CardContent } from '@/Components/ui/card';
import { Input } from '@/Components/ui/input';
import { Label } from '@/Components/ui/label';
import { Textarea } from '@/Components/ui/textarea';
import PersonnelLayout from '@/Layouts/PersonnelLayout';
import { translateTemplate } from '@/Lib/i18n';

type Props = {
    mission: {
        id: string;
        display_id: string;
        title: string;
        location: string;
    };
    proof: {
        notes: string;
        work_location: string | null;
        location_note: string | null;
        work_location_source: string | null;
        submitted_at: string | null;
        photos: string[];
    };
};

const locationSourceLabel: Record<string, string> = {
    onsite_gps: 'Work-site GPS captured at submission',
    mission_location: 'Assigned work location selected when submitted',
    manual: 'Personnel-entered location at submission',
};

export default function EditProof({ mission, proof }: Props) {
    const { data, setData, patch, processing, errors } = useForm({
        notes: proof.notes,
        work_location: proof.work_location ?? '',
        location_note: proof.location_note ?? '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        patch(`/personnel/missions/${mission.id}/proof`, { preserveScroll: true });
    };

    return (
        <PersonnelLayout title={translateTemplate('Edit completion report — {id}', { id: mission.display_id })}>
            <Head title={translateTemplate('Edit completion report — {id}', { id: mission.display_id })} />
            <div className="mx-auto w-full max-w-3xl space-y-6">
                <div>
                    <Button variant="ghost" className="mb-3 h-auto cursor-pointer p-0 text-xs font-bold text-slate-600 hover:text-slate-900" asChild>
                        <Link href={`/personnel/missions/${mission.id}`}>
                            <ArrowLeft className="mr-2 h-4 w-4" />
                            Back to mission
                        </Link>
                    </Button>
                    <h1 className="text-2xl font-black tracking-tight text-slate-900 sm:text-3xl">Edit Completion Report</h1>
                    <p className="mt-1 text-xs font-medium text-slate-500">{mission.display_id} · {mission.title}</p>
                </div>

                <div role="note" className="rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-relaxed text-amber-950">
                    Correct your notes and work location before an administrator reviews the mission. Submitted photos and location records cannot be changed. Your edits will be saved for review.
                </div>

                <Card className="border-slate-200/80 bg-white shadow-2xs">
                    <CardContent className="space-y-5 p-5 sm:p-7">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h2 className="text-sm font-black text-slate-900">Submitted report</h2>
                                <p className="mt-1 text-xs text-slate-500">
                                    Sent {proof.submitted_at ?? 'time unavailable'} · {locationSourceLabel[proof.work_location_source ?? ''] ?? 'Location saved when submitted'}
                                </p>
                            </div>
                            <Badge variant="outline" className="border-blue-200 bg-blue-50 text-blue-800">Photos cannot be changed</Badge>
                        </div>
                        {proof.photos.length > 0 ? (
                            <div className="flex flex-wrap gap-3">
                                {proof.photos.map((photo, index) => (
                                    <img key={`${photo}-${index}`} src={photo} alt={translateTemplate('Evidence photo {number}', { number: index + 1 })} className="h-24 w-24 rounded-xl border border-slate-200 object-cover" />
                                ))}
                            </div>
                        ) : (
                            <p className="flex items-center gap-2 text-xs text-slate-500"><Image className="h-4 w-4" /> No photo previews are available.</p>
                        )}
                    </CardContent>
                </Card>

                <form onSubmit={submit} className="space-y-5">
                    <Card className="border-slate-200/80 bg-white shadow-2xs">
                        <CardContent className="space-y-5 p-5 sm:p-7">
                            <label className="block space-y-2">
                                <Label htmlFor="proof-work-location">Work location</Label>
                                <Input
                                    id="proof-work-location"
                                    value={data.work_location}
                                    onChange={(event) => setData('work_location', event.target.value)}
                                    required
                                    maxLength={255}
                                    className="h-11 rounded-xl"
                                />
                                {errors.work_location && <span role="alert" className="block text-xs text-red-600">{errors.work_location}</span>}
                            </label>

                            <label className="block space-y-2">
                                <Label htmlFor="proof-location-note">Location details (optional)</Label>
                                <Textarea
                                    id="proof-location-note"
                                    value={data.location_note}
                                    onChange={(event) => setData('location_note', event.target.value)}
                                    maxLength={500}
                                    rows={3}
                                    placeholder="Clarify the work location or access point."
                                    className="resize-y rounded-xl"
                                />
                                {errors.location_note && <span role="alert" className="block text-xs text-red-600">{errors.location_note}</span>}
                            </label>

                            <label className="block space-y-2">
                                <Label htmlFor="proof-notes">Execution notes</Label>
                                <Textarea
                                    id="proof-notes"
                                    value={data.notes}
                                    onChange={(event) => setData('notes', event.target.value)}
                                    required
                                    minLength={20}
                                    maxLength={2000}
                                    rows={7}
                                    className="resize-y rounded-xl"
                                />
                                <span className="text-xs text-slate-500">{data.notes.trim().length}/20 minimum characters</span>
                                {errors.notes && <span role="alert" className="block text-xs text-red-600">{errors.notes}</span>}
                            </label>
                        </CardContent>
                    </Card>

                    <div className="flex flex-col gap-3 sm:flex-row">
                        <Button type="submit" disabled={processing || data.notes.trim().length < 20 || !data.work_location.trim()} className="h-11 rounded-xl bg-blue-700 px-5 text-xs font-black text-white hover:bg-blue-800">
                            <Save className="mr-2 h-4 w-4" />
                            {processing ? 'Saving corrections…' : 'Save corrections'}
                        </Button>
                        <Button type="button" variant="outline" asChild className="h-11 rounded-xl px-5 text-xs font-bold">
                            <Link href={`/personnel/missions/${mission.id}`}>Cancel</Link>
                        </Button>
                    </div>
                </form>
            </div>
        </PersonnelLayout>
    );
}
