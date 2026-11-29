import { useState } from 'react';
import { TileLayer } from 'react-leaflet';
import { MAP_BASEMAPS, type MapBasemapId } from '@/Lib/mapUtils';
import { useResidentTheme } from '@/Layouts/ResidentLayout';
import { cn } from '@/Lib/utils';

const STORAGE_KEY = 'mission-lokal-map-basemap';

function readStoredBasemap(fallback: MapBasemapId): MapBasemapId {
    if (typeof window === 'undefined') {
        return fallback;
    }

    try {
        const saved = window.localStorage.getItem(STORAGE_KEY);
        if (saved && saved in MAP_BASEMAPS) {
            return saved as MapBasemapId;
        }
    } catch {}

    return fallback;
}

export function useMapBasemap(defaultId: MapBasemapId = 'streets') {
    const [basemap, setBasemapState] = useState<MapBasemapId>(() => readStoredBasemap(defaultId));

    const setBasemap = (id: MapBasemapId) => {
        setBasemapState(id);
        try {
            window.localStorage.setItem(STORAGE_KEY, id);
        } catch {}
    };

    return { basemap, setBasemap, layer: MAP_BASEMAPS[basemap] };
}

export function MapBasemapTiles({ basemap }: { basemap: MapBasemapId }) {
    const layer = MAP_BASEMAPS[basemap];

    return (
        <>
            <TileLayer
                key={layer.id}
                attribution={layer.attribution}
                url={layer.url}
                maxZoom={layer.maxZoom}
            />
            {layer.overlays?.map((overlayUrl) => (
                <TileLayer
                    key={`${layer.id}-${overlayUrl}`}
                    url={overlayUrl}
                    pane="overlayPane"
                    maxZoom={layer.maxZoom}
                />
            ))}
        </>
    );
}

type ToggleProps = {
    value: MapBasemapId;
    onChange: (id: MapBasemapId) => void;
    className?: string;
};

export function MapBasemapToggle({ value, onChange, className }: ToggleProps) {
    const theme = useResidentTheme();

    return (
        <div
            className={cn(
                `absolute right-2 top-2 z-[500] flex max-w-[calc(100%-1rem)] flex-wrap rounded-2xl border ${theme.cardBorder} ${theme.cardBg} shadow-lg backdrop-blur-md p-1.5 gap-1`,
                className,
            )}
            role="group"
            aria-label="Map view"
        >
            {(Object.values(MAP_BASEMAPS)).map((layer) => (
                <button
                    key={layer.id}
                    type="button"
                    onClick={() => onChange(layer.id)}
                    className={cn(
                        'shrink-0 whitespace-nowrap rounded-xl px-3 py-1.5 text-xs font-black transition-all cursor-pointer shadow-2xs',
                        value === layer.id
                            ? `${theme.primaryBg} text-white shadow-sm`
                            : `${theme.textMuted} ${theme.hoverBg}`,
                    )}
                >
                    {layer.label}
                </button>
            ))}
        </div>
    );
}