import { MapContainer, Marker, Popup } from 'react-leaflet';
import L from 'leaflet';
import MapInvalidateSize from '@/Components/maps/MapInvalidateSize';
import { MapBasemapTiles, MapBasemapToggle, useMapBasemap } from '@/Components/maps/MapBasemap';
import { createPinIcon, severityColors } from '@/Lib/mapUtils';
import { useResidentTheme } from '@/Layouts/ResidentLayout';
import type { MapPin, Severity } from '@/Types';

import iconRetina from 'leaflet/dist/images/marker-icon-2x.png';
import icon from 'leaflet/dist/images/marker-icon.png';
import shadow from 'leaflet/dist/images/marker-shadow.png';

const defaultIcon = L.icon({
    iconUrl: icon,
    iconRetinaUrl: iconRetina,
    shadowUrl: shadow,
    iconSize: [25, 41],
    iconAnchor: [12, 41],
});
L.Marker.prototype.options.icon = defaultIcon;

type Props = {
    center: [number | null, number | null];
    zoom?: number;
    pins?: MapPin[];
    className?: string;
    showLegend?: boolean;
    interactive?: boolean;
    onPinDrop?: (lat: number, lng: number) => void;
};

const legendLevels: Severity[] = ['critical', 'high', 'medium', 'low'];

function coordinate(value: unknown): number | null {
    if (value === null || value === undefined || (typeof value === 'string' && value.trim() === '')) {
        return null;
    }
    const number = typeof value === 'number' ? value : Number(value);
    return Number.isFinite(number) ? number : null;
}

function mapPosition(lat: unknown, lng: unknown): [number, number] | null {
    const latitude = coordinate(lat);
    const longitude = coordinate(lng);
    if (latitude === null || longitude === null || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) {
        return null;
    }

    return [latitude, longitude];
}

export default function MapView({
    center,
    zoom = 15,
    pins = [],
    className = 'h-64',
    showLegend = false,
    interactive = true,
}: Props) {
    const theme = useResidentTheme();
    const { basemap, setBasemap } = useMapBasemap();
    const safeCenter = mapPosition(center[0], center[1]);
    const safePins = pins.flatMap((pin) => {
        const position = mapPosition(pin.lat, pin.lng);
        return position ? [{ ...pin, lat: position[0], lng: position[1] }] : [];
    });

    if (!safeCenter) {
        return (
            <div className={className}>
                <div className={`flex h-full items-center justify-center rounded-2xl border px-4 text-center text-xs font-semibold ${theme.cardBorder} ${theme.cardBg} ${theme.textMuted} ${interactive ? 'min-h-[14rem]' : 'min-h-0'}`}>
                    Map coordinates are unavailable for this record.
                </div>
            </div>
        );
    }

    return (
        <div className={className}>
            <div className={`relative h-full overflow-hidden rounded-2xl border ${theme.cardBorder} shadow-md ${theme.cardBg} ${interactive ? 'min-h-[14rem]' : 'min-h-0'}`}>
                <MapContainer
                    center={safeCenter}
                    zoom={zoom}
                    scrollWheelZoom={interactive}
                    dragging={interactive}
                    zoomControl={interactive}
                    doubleClickZoom={interactive}
                    className="h-full w-full z-0"
                >
                    <MapInvalidateSize />
                    <MapBasemapTiles basemap={basemap} />
                    {safePins.map((pin) => {
                        const severity = (pin.severity ?? 'medium') as Severity;
                        return (
                            <Marker
                                key={pin.id}
                                position={[pin.lat, pin.lng]}
                                icon={createPinIcon(severity)}
                            >
                                <Popup>
                                    <div className="min-w-[150px] text-xs p-1.5 space-y-1">
                                        <p className={`font-black ${theme.textMain}`}>{pin.title}</p>
                                        <p className={`capitalize text-[11px] ${theme.textMuted} font-bold`}>{severity} severity</p>
                                    </div>
                                </Popup>
                            </Marker>
                        );
                    })}
                </MapContainer>
                {interactive && <MapBasemapToggle value={basemap} onChange={setBasemap} />}
                {showLegend && (
                    <div className={`pointer-events-none absolute bottom-3 left-3 z-[400] rounded-xl border ${theme.cardBorder} ${theme.cardBg} px-3 py-2 text-[10px] shadow-md backdrop-blur-xs`}>
                        <p className={`mb-1.5 font-black uppercase tracking-wider ${theme.textMuted}`}>Severity</p>
                        <div className="flex flex-wrap gap-x-3 gap-y-1.5">
                            {legendLevels.map((level) => (
                                <span key={level} className={`flex items-center gap-1.5 capitalize font-bold ${theme.textMain}`}>
                                    <span
                                        className="inline-block h-2.5 w-2.5 rounded-full shadow-2xs"
                                        style={{ background: severityColors[level] }}
                                    />
                                    {level}
                                </span>
                            ))}
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}