import { Palette, Check } from 'lucide-react';
import { useState, useEffect, useRef } from 'react';
import { RESIDENT_THEMES, getResidentTheme, setResidentTheme, type ResidentThemeId } from '@/Lib/residentThemes';
import { Button } from '@/Components/ui/button';
import { useResidentTheme } from '@/Layouts/ResidentLayout';

export default function ThemePickerModal() {
    const theme = useResidentTheme();
    const [currentTheme, setCurrentTheme] = useState<ResidentThemeId>(() => getResidentTheme().id);
    const [isOpen, setIsOpen] = useState(false);
    const pickerRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const handleSync = () => setCurrentTheme(getResidentTheme().id);
        window.addEventListener('resident-theme-change', handleSync);
        return () => window.removeEventListener('resident-theme-change', handleSync);
    }, []);

    useEffect(() => {
        if (!isOpen) return;

        const closeOnOutsidePointer = (event: PointerEvent) => {
            if (event.target instanceof Node && !pickerRef.current?.contains(event.target)) {
                setIsOpen(false);
            }
        };
        const closeOnEscape = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setIsOpen(false);
        };

        document.addEventListener('pointerdown', closeOnOutsidePointer);
        document.addEventListener('keydown', closeOnEscape);
        return () => {
            document.removeEventListener('pointerdown', closeOnOutsidePointer);
            document.removeEventListener('keydown', closeOnEscape);
        };
    }, [isOpen]);

    const selectTheme = (id: ResidentThemeId) => {
        setResidentTheme(id);
        setCurrentTheme(id);
        setIsOpen(false);
    };

    return (
        <div ref={pickerRef} className="relative">
            <Button
                variant="ghost"
                size="icon"
                onClick={() => setIsOpen(!isOpen)}
                aria-expanded={isOpen}
                aria-controls="resident-theme-picker"
                className={`rounded-2xl h-10 w-10 sm:h-11 sm:w-11 ${theme.textMuted} ${theme.hoverBg} hover:opacity-100 transition-colors cursor-pointer`}
                title="Customize Portal Color Palette"
            >
                <Palette className="h-5 w-5" />
            </Button>

            {isOpen && (
                <div
                id="resident-theme-picker"
                className={`fixed left-1/2 top-16 z-50 w-64 max-w-[calc(100vw-1.5rem)] max-h-[calc(100dvh-5rem)] -translate-x-1/2 overflow-y-auto overscroll-contain rounded-3xl border ${theme.cardBorder} ${theme.cardBg} p-5 shadow-2xl space-y-4 sm:absolute sm:left-auto sm:right-0 sm:top-14 sm:translate-x-0`}
                >
                <div className={`flex items-center justify-between border-b ${theme.dividerColor} pb-3`}>
                    <h4 className={`text-xs font-black uppercase tracking-wider ${theme.textMain}`}>Select Palette</h4>
                    <span className={`text-[10px] font-black ${theme.primaryText} ${theme.badgeBg} px-2.5 py-1 rounded-xl border ${theme.badgeBorder}`}>Resident UI</span>
                </div>
                <div className="space-y-2">
                    {Object.values(RESIDENT_THEMES).map((t) => (
                        <button
                            key={t.id}
                            type="button"
                            onClick={() => selectTheme(t.id)}
                            className={`flex w-full items-center justify-between rounded-2xl p-3 text-xs font-black transition-all cursor-pointer border ${
                                currentTheme === t.id
                                    ? `${t.badgeBg} ${t.primaryText} ${t.badgeBorder} shadow-2xs`
                                    : `${theme.cardBg} ${theme.textMuted} ${theme.cardBorder} ${theme.hoverBg}`
                            }`}
                        >
                            <div className="flex items-center gap-3">
                                <span className="h-4 w-4 rounded-full border border-white shadow-xs" style={{ backgroundColor: t.previewColor }} />
                                <span>{t.name}</span>
                            </div>
                            {currentTheme === t.id && <Check className={`h-4 w-4 ${theme.primaryText}`} />}
                        </button>
                    ))}
                </div>
                </div>
            )}
        </div>
    );
}