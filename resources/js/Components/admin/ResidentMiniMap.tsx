import { MapContainer, Marker, TileLayer } from 'react-leaflet';
import L from 'leaflet';
import MapInvalidateSize from '@/Components/maps/MapInvalidateSize';
import { OSM_ATTRIBUTION, OSM_TILE_URL } from '@/Lib/mapUtils';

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
    lat: number | null;
    lng: number | null;
    className?: string;
};

export default function ResidentMiniMap({ lat, lng, className = 'h-36' }: Props) {
    if (lat === null || lng === null || !Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) {
        return (
            <div className={`flex items-center justify-center rounded-2xl border border-slate-200/80 bg-slate-50 px-4 text-center text-xs font-semibold text-slate-500 ${className}`}>
                No concern location has been recorded.
            </div>
        );
    }

    return (
        <div className={`overflow-hidden rounded-2xl border border-slate-200/80 shadow-2xs bg-white ${className}`}>
            <MapContainer
                center={[lat, lng]}
                zoom={15}
                scrollWheelZoom={false}
                dragging={false}
                zoomControl={false}
                className="h-full w-full z-0"
            >
                <MapInvalidateSize />
                <TileLayer attribution={OSM_ATTRIBUTION} url={OSM_TILE_URL} />
                <Marker position={[lat, lng]} />
            </MapContainer>
        </div>
    );
}