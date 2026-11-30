import L from 'leaflet';

const DEFAULT_LAT = 30.04442;
const DEFAULT_LNG = 31.23571;
const DEFAULT_RADIUS = 150;

function createPinIcon() {
    return L.divIcon({
        className: 'erp-geofence-pin',
        iconSize: [34, 42],
        iconAnchor: [17, 40],
        html: `
            <svg width="34" height="42" viewBox="0 0 34 42" fill="none" xmlns="http://www.w3.org/2000/svg" style="filter: drop-shadow(0 2px 4px rgba(15,23,42,0.35));">
                <path d="M17 1C8.716 1 2 7.716 2 16c0 10.5 15 24 15 24s15-13.5 15-24C32 7.716 25.284 1 17 1Z" fill="#1D4ED8" stroke="#FFFFFF" stroke-width="2.5"/>
                <circle cx="17" cy="16" r="5.5" fill="#FFFFFF"/>
            </svg>
        `,
    });
}

function clamp(num, min, max) {
    return Math.min(max, Math.max(min, num));
}

function parseCoordinate(value, fallback, min, max) {
    const parsed = Number.parseFloat(String(value ?? '').trim());
    if (!Number.isFinite(parsed)) {
        return fallback;
    }
    return clamp(parsed, min, max);
}

function parseRadius(value, fallback) {
    const parsed = Number.parseInt(String(value ?? '').trim(), 10);
    if (!Number.isFinite(parsed)) {
        return fallback;
    }
    return clamp(parsed, 10, 10000);
}

function setLivewireInputValue(input, value) {
    if (!input) {
        return;
    }
    input.value = String(value);
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.dispatchEvent(new Event('change', { bubbles: true }));
}

function initGeofenceMap(root) {
    if (!root || root.dataset.mapInitialized === '1') {
        return;
    }

    const canvas = root.querySelector('[data-map-canvas]');
    if (!canvas) {
        return;
    }

    root.dataset.mapInitialized = '1';

    const form = root.closest('form') ?? document;
    const latInput = form.querySelector('#geofence-lat-input');
    const lngInput = form.querySelector('#geofence-lng-input');
    const radiusInput = form.querySelector('#geofence-radius-input');
    const locationNameInput = form.querySelector('#geofence-location-name-input');

    const radiusSlider = root.querySelector('#geofence-radius-slider');
    const radiusBadge = root.querySelector('[data-radius-badge]');
    const coordsPreview = root.querySelector('[data-coords-preview]');
    const tileWarning = root.querySelector('[data-map-tile-warning]');
    const searchInput = root.querySelector('#geofence-address-search');
    const searchButton = root.querySelector('#geofence-address-search-btn');
    const searchResults = root.querySelector('[data-search-results]');
    const searchStatus = root.querySelector('[data-search-status]');
    const fitButton = root.querySelector('[data-fit-geofence]');
    const myLocationButton = root.querySelector('[data-use-my-location]');

    const initLat = parseCoordinate(latInput?.value || root.dataset.initialLat, DEFAULT_LAT, -90, 90);
    const initLng = parseCoordinate(lngInput?.value || root.dataset.initialLng, DEFAULT_LNG, -180, 180);
    const initRadius = parseRadius(radiusInput?.value || root.dataset.initialRadius, DEFAULT_RADIUS);

    const map = L.map(canvas, {
        center: [initLat, initLng],
        zoom: 16,
        zoomControl: true,
    });

    const tileLayer = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
        maxZoom: 19,
        attribution: '&copy; OpenStreetMap contributors',
    });

    let tileErrors = 0;
    tileLayer.on('tileerror', () => {
        tileErrors += 1;
        if (tileErrors >= 2 && tileWarning) {
            tileWarning.classList.remove('hidden');
        }
    });
    tileLayer.on('tileload', () => {
        if (tileWarning) {
            tileWarning.classList.add('hidden');
        }
    });
    tileLayer.addTo(map);

    const marker = L.marker([initLat, initLng], {
        draggable: true,
        icon: createPinIcon(),
    }).addTo(map);

    const circle = L.circle([initLat, initLng], {
        radius: initRadius,
        color: '#1d4ed8',
        weight: 2,
        fillColor: '#3b82f6',
        fillOpacity: 0.18,
    }).addTo(map);

    const updateVisualSummary = (lat, lng, radius) => {
        if (radiusBadge) {
            radiusBadge.textContent = `${radius} م`;
        }
        if (coordsPreview) {
            coordsPreview.textContent = `${lat.toFixed(7)}, ${lng.toFixed(7)}`;
        }
        if (radiusSlider) {
            radiusSlider.value = String(clamp(radius, 10, 2000));
        }
    };

    const applyFromMap = (lat, lng, shouldCenter = false) => {
        const cleanLat = clamp(lat, -90, 90);
        const cleanLng = clamp(lng, -180, 180);
        const radius = parseRadius(radiusInput?.value, DEFAULT_RADIUS);

        marker.setLatLng([cleanLat, cleanLng]);
        circle.setLatLng([cleanLat, cleanLng]);
        circle.setRadius(radius);

        setLivewireInputValue(latInput, cleanLat.toFixed(7));
        setLivewireInputValue(lngInput, cleanLng.toFixed(7));
        updateVisualSummary(cleanLat, cleanLng, radius);

        if (shouldCenter) {
            map.setView([cleanLat, cleanLng], Math.max(map.getZoom(), 16));
        }
    };

    const syncFromInputs = (shouldPan = true) => {
        const lat = parseCoordinate(latInput?.value, marker.getLatLng().lat, -90, 90);
        const lng = parseCoordinate(lngInput?.value, marker.getLatLng().lng, -180, 180);
        const radius = parseRadius(radiusInput?.value, DEFAULT_RADIUS);

        marker.setLatLng([lat, lng]);
        circle.setLatLng([lat, lng]);
        circle.setRadius(radius);
        updateVisualSummary(lat, lng, radius);

        if (shouldPan) {
            map.panTo([lat, lng]);
        }
    };

    // Populate initial inputs when configuring a branch for the first time
    if (latInput && latInput.value.trim() === '') {
        setLivewireInputValue(latInput, initLat.toFixed(7));
    }
    if (lngInput && lngInput.value.trim() === '') {
        setLivewireInputValue(lngInput, initLng.toFixed(7));
    }
    updateVisualSummary(initLat, initLng, initRadius);

    marker.on('drag', () => {
        const pos = marker.getLatLng();
        circle.setLatLng(pos);
        updateVisualSummary(pos.lat, pos.lng, parseRadius(radiusInput?.value, DEFAULT_RADIUS));
    });

    marker.on('dragend', () => {
        const pos = marker.getLatLng();
        applyFromMap(pos.lat, pos.lng, false);
    });

    map.on('click', (event) => {
        applyFromMap(event.latlng.lat, event.latlng.lng, false);
    });

    latInput?.addEventListener('change', () => syncFromInputs(true));
    lngInput?.addEventListener('change', () => syncFromInputs(true));

    radiusInput?.addEventListener('input', () => syncFromInputs(false));
    radiusInput?.addEventListener('change', () => syncFromInputs(false));

    radiusSlider?.addEventListener('input', () => {
        const nextRadius = parseRadius(radiusSlider.value, DEFAULT_RADIUS);
        setLivewireInputValue(radiusInput, nextRadius);
        const pos = marker.getLatLng();
        circle.setRadius(nextRadius);
        updateVisualSummary(pos.lat, pos.lng, nextRadius);
    });

    fitButton?.addEventListener('click', () => {
        map.fitBounds(circle.getBounds(), { padding: [28, 28], maxZoom: 18 });
    });

    myLocationButton?.addEventListener('click', () => {
        if (!navigator.geolocation) {
            if (searchStatus) {
                searchStatus.textContent = 'المتصفح الحالي لا يدعم خدمة تحديد الموقع؛ أدخل الإحداثيات يدويًا.';
            }
            return;
        }
        myLocationButton.disabled = true;
        navigator.geolocation.getCurrentPosition(
            (position) => {
                myLocationButton.disabled = false;
                applyFromMap(position.coords.latitude, position.coords.longitude, true);
                if (searchStatus) {
                    searchStatus.textContent = `تم التقاط موقعك الحالي بدقة ±${Math.round(position.coords.accuracy)} م.`;
                }
            },
            () => {
                myLocationButton.disabled = false;
                if (searchStatus) {
                    searchStatus.textContent = 'تعذر الحصول على موقع المتصفح؛ يمكنك تحريك الدبوس أو إدخال الإحداثيات يدويًا.';
                }
            },
            { enableHighAccuracy: true, timeout: 10000 }
        );
    });

    const runAddressSearch = async () => {
        const query = String(searchInput?.value ?? '').trim();
        if (!query) {
            return;
        }
        if (searchResults) {
            searchResults.replaceChildren();
        }
        if (searchStatus) {
            searchStatus.textContent = 'جارٍ البحث عن العنوان...';
        }
        if (searchButton) {
            searchButton.disabled = true;
        }

        try {
            const url = `https://nominatim.openstreetmap.org/search?format=jsonv2&limit=5&accept-language=ar,en&q=${encodeURIComponent(query)}`;
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const items = await response.json();
            if (!Array.isArray(items) || items.length === 0) {
                if (searchStatus) {
                    searchStatus.textContent = 'لم يتم العثور على نتائج مطابقة؛ يمكنك وضع الدبوس يدويًا على الخريطة.';
                }
                return;
            }
            if (searchStatus) {
                searchStatus.textContent = 'اختر نتيجة لتحديث موقع الفرع على الخريطة:';
            }
            items.forEach((item) => {
                const lat = Number.parseFloat(item.lat);
                const lon = Number.parseFloat(item.lon);
                if (!Number.isFinite(lat) || !Number.isFinite(lon) || !searchResults) {
                    return;
                }
                const button = document.createElement('button');
                button.type = 'button';
                button.className = 'w-full rounded-md border border-slate-200 bg-white px-3 py-2 text-start text-xs text-slate-700 hover:border-blue-400 hover:bg-blue-50 transition';
                button.textContent = String(item.display_name || `${lat.toFixed(5)}, ${lon.toFixed(5)}`);
                button.addEventListener('click', () => {
                    applyFromMap(lat, lon, true);
                    map.setView([lat, lon], 17);
                    if (locationNameInput && locationNameInput.value.trim() === '') {
                        const shortName = String(item.display_name || '').split(',')[0]?.trim();
                        if (shortName) {
                            setLivewireInputValue(locationNameInput, shortName.slice(0, 180));
                        }
                    }
                    searchResults.replaceChildren();
                    if (searchStatus) {
                        searchStatus.textContent = `تم تحديد الموقع: ${lat.toFixed(7)}, ${lon.toFixed(7)}`;
                    }
                });
                searchResults.appendChild(button);
            });
        } catch {
            if (searchStatus) {
                searchStatus.textContent = 'تعذر الاتصال بخدمة البحث عن العناوين؛ حرّك الدبوس أو أدخل الإحداثيات يدويًا.';
            }
        } finally {
            if (searchButton) {
                searchButton.disabled = false;
            }
        }
    };

    searchButton?.addEventListener('click', runAddressSearch);
    searchInput?.addEventListener('keydown', (event) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            runAddressSearch();
        }
    });

    if (typeof ResizeObserver !== 'undefined') {
        const ro = new ResizeObserver(() => map.invalidateSize());
        ro.observe(canvas);
    }

    setTimeout(() => {
        map.invalidateSize();
        map.fitBounds(circle.getBounds(), { padding: [36, 36], maxZoom: 16 });
    }, 120);
}

function scanAndInitGeofenceMaps() {
    document.querySelectorAll('[data-erp-geofence-map]:not([data-map-initialized])').forEach(initGeofenceMap);
}

if (typeof window !== 'undefined') {
    document.addEventListener('DOMContentLoaded', scanAndInitGeofenceMaps);
    document.addEventListener('livewire:navigated', scanAndInitGeofenceMaps);

    window.addEventListener('geofence-editor-opened', () => {
        requestAnimationFrame(() => {
            scanAndInitGeofenceMaps();
            const panel = document.getElementById('geofence-editor-panel');
            if (panel) {
                panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });

    const observer = new MutationObserver(() => {
        scanAndInitGeofenceMaps();
    });
    if (document.body) {
        observer.observe(document.body, { childList: true, subtree: true });
    } else {
        document.addEventListener('DOMContentLoaded', () => {
            observer.observe(document.body, { childList: true, subtree: true });
        });
    }
}
