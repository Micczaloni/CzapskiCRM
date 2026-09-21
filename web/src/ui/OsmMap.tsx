import { useEffect, useRef } from 'react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';

type Props = {
  lat: number;
  lon: number;
  label?: string;
  className?: string;
  zoom?: number;
};

export function OsmMap({ lat, lon, label, className, zoom = 16 }: Props) {
  const boxRef = useRef<HTMLDivElement>(null);
  const mapRef = useRef<L.Map | null>(null);
  const markerRef = useRef<L.Marker | null>(null);

  useEffect(() => {
    const el = boxRef.current;
    if (!el) return;

    if (!mapRef.current) {
      const map = L.map(el, {
        scrollWheelZoom: false,
        attributionControl: true,
      }).setView([lat, lon], zoom);
      L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>',
      }).addTo(map);
      mapRef.current = map;
    }

    const map = mapRef.current;
    map.setView([lat, lon], zoom);
    if (markerRef.current) {
      markerRef.current.setLatLng([lat, lon]);
      if (label) markerRef.current.bindPopup(label);
    } else {
      const marker = L.marker([lat, lon]);
      if (label) marker.bindPopup(label);
      marker.addTo(map);
      markerRef.current = marker;
    }

    const t = window.setTimeout(() => map.invalidateSize(), 80);
    return () => window.clearTimeout(t);
  }, [lat, lon, label, zoom]);

  useEffect(() => {
    return () => {
      mapRef.current?.remove();
      mapRef.current = null;
      markerRef.current = null;
    };
  }, []);

  return <div ref={boxRef} className={className || 'h-80 w-full'} role="img" aria-label={label || 'Mapa'} />;
}
