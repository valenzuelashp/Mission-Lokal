import { Head, router, usePage } from '@inertiajs/react';
import { Layers, Radio } from 'lucide-react';
import { useMemo, useState } from 'react';
import AdminFullMap from '@/Components/admin/AdminFullMap';
import MapPinSidebar from '@/Components/admin/MapPinSidebar';
import AdminLayout from '@/Layouts/AdminLayout';
import { mapFilterCounts } from '@/Lib/adminCounts';
import type { AdminMapPageProps, IncidentTypeIcon, MapPinStatus, Severity } from '@/Types';

export default function MapPage(props: Partial<AdminMapPageProps>) {
    const allPins = props.pins ?? [];
    const hotspots = props.hotspots ?? [];
    const totalPins = props.total_pins ?? allPins.length;
    const { url } = usePage();
    const queryParams = new URLSearchParams(url.split('?')[1] ?? '');
    const [serverFrom, setServerFrom] = useState(queryParams.get('from') ?? '');
    const [serverTo, setServerTo] = useState(queryParams.get('to') ?? '');

    const [severity, setSeverity] = useState<'all' | Severity>('all');
    const [status, setStatus] = useState<'all' | MapPinStatus>('all');
    const [type, setType] = useState<'all' | IncidentTypeIcon>('all');
    const [search, setSearch] = useState('');
    const [showHotspots, setShowHotspots] = useState(true);
    const [selectedId, setSelectedId] = useState<string | null>(null);

    const filtered = useMemo(() => {
        const q = search.toLowerCase();

        return allPins.filter((pin) => {
            const matchesSeverity = severity === 'all' || pin.severity === severity;
            const matchesStatus = status === 'all' || pin.status === status;
            const matchesType = type === 'all' || pin.type_icon === type;
            const matchesSearch =
                !q ||
                pin.incident_type.toLowerCase().includes(q) ||
                pin.location_label.toLowerCase().includes(q) ||
                pin.report_id.toLowerCase().includes(q);

            return matchesSeverity && matchesStatus && matchesType && matchesSearch;
        });
    }, [allPins, severity, status, type, search]);

    const counts = props.counts ?? mapFilterCounts(allPins);
    const activeCount = counts.status_active ?? allPins.filter((p) => p.status === 'active').length;

    const visitMapBounds = (from: string, to: string) => {
        const params = new URLSearchParams(url.split('?')[1] ?? '');
        if (from) params.set('from', from); else params.delete('from');
        if (to) params.set('to', to); else params.delete('to');
        router.replace({ url: `/admin/map${params.size ? `?${params.toString()}` : ''}`, preserveState: true, preserveScroll: true });
    };

    return (
        <AdminLayout title="Mission-Lokal Admin: Map">
            <Head title="Operations Map" />

            <div className="mx-auto max-w-[100rem] space-y-6 pb-12">
                
                {/* Header Title Block */}
                <div className="flex flex-col md:flex-row md:items-end justify-between gap-4 pb-3 border-b border-slate-200/60">
                    <div>
                        <div className="flex items-center gap-2 mb-1">
                            <span className="inline-flex items-center gap-1 text-[11px] font-black uppercase tracking-wider text-blue-700 bg-blue-50 px-2.5 py-0.5 rounded-md border border-blue-100">
                                <Radio className="h-3 w-3 animate-pulse text-blue-600" /> Live GIS Telemetry
                            </span>
                        </div>
                        <h1 className="text-2xl sm:text-3xl font-black tracking-tight text-slate-900">
                            Geospatial Operations Radar
                        </h1>
                        <p className="mt-1 text-xs sm:text-sm font-medium text-slate-500">
                            Live municipal incident pins and AI-predicted risk hotspot zones across the barangay sector.
                        </p>
                    </div>

                    <div className="flex items-center gap-2 text-xs font-bold text-slate-700 bg-white px-4 py-2 rounded-2xl border border-slate-200/80 shadow-2xs shrink-0 self-start md:self-auto">
                        <Layers className="h-4 w-4 text-blue-600" />
                        <span>
                            <strong className="text-slate-900">{activeCount}</strong> active pins ·{' '}
                            <strong className="text-slate-900">{totalPins}</strong> reports with coordinates ·{' '}
                            <strong className="text-rose-600">{hotspots.length}</strong> risk zones
                        </span>
                    </div>
                </div>
                {totalPins > allPins.length && (
                    <p className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs font-medium text-amber-900" role="status">
                        Showing the {allPins.length} newest map pins out of {totalPins} reports with coordinates. Narrow the date range to view a smaller set; filter counts include all matching reports.
                    </p>
                )}

                <div className="flex flex-wrap items-end gap-3 rounded-2xl border border-slate-200/80 bg-white p-4">
                    <label className="text-xs font-bold text-slate-600">From
                        <input type="date" value={serverFrom} onChange={(event) => { setServerFrom(event.target.value); visitMapBounds(event.target.value, serverTo); }} className="ml-2 h-9 rounded-xl border border-slate-200 px-3 text-xs" />
                    </label>
                    <label className="text-xs font-bold text-slate-600">To
                        <input type="date" value={serverTo} onChange={(event) => { setServerTo(event.target.value); visitMapBounds(serverFrom, event.target.value); }} className="ml-2 h-9 rounded-xl border border-slate-200 px-3 text-xs" />
                    </label>
                </div>

                {/* Responsive Container: Full vertical view on desktop, stacked on mobile with no clipped borders */}
                <div className="flex flex-col gap-6 lg:grid lg:h-[calc(100vh-13rem)] lg:min-h-[600px] lg:grid-cols-[380px_1fr] items-stretch">
                    <div className="h-[500px] lg:h-full overflow-hidden rounded-3xl border border-slate-200/80 bg-white shadow-2xs flex flex-col">
                        <MapPinSidebar
                            pins={filtered}
                            selectedId={selectedId}
                            onSelect={setSelectedId}
                            severity={severity}
                            onSeverity={setSeverity}
                            status={status}
                            onStatus={setStatus}
                            type={type}
                            onType={setType}
                            search={search}
                            onSearch={setSearch}
                            showHotspots={showHotspots}
                            onToggleHotspots={() => setShowHotspots((v) => !v)}
                            counts={counts}
                        />
                    </div>
                    <div className="h-[560px] lg:h-full w-full rounded-3xl overflow-hidden border border-slate-200/80 bg-white shadow-2xs relative">
                        <AdminFullMap
                            pins={filtered}
                            hotspots={hotspots}
                            showHotspots={showHotspots}
                            selectedId={selectedId}
                            onSelect={setSelectedId}
                            className="h-full w-full"
                        />
                    </div>
                </div>
            </div>
        </AdminLayout>
    );
}