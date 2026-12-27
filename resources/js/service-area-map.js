import { CRS, imageOverlay, latLngBounds, map } from 'leaflet';
import 'leaflet/dist/leaflet.css';

const image = document.getElementById('service-area-image').content.querySelector('img');
const container = document.getElementById('service-area-map');
const zoomIn = document.getElementById('map-zoom-in');
const zoomOut = document.getElementById('map-zoom-out');
const reset = document.getElementById('map-reset');
const bounds = latLngBounds([0, 0], [image.height, image.width]);

let viewer;

function initialiseMap() {
    const dialog = container.closest('dialog');
    dialog.setAttribute('aria-labelledby', 'map-heading');

    viewer = map(container, {
        crs: CRS.Simple,
        maxBounds: bounds,
        maxBoundsViscosity: 1,
        maxZoom: 1,
        zoomSnap: 0,
        zoomDelta: 0.5,
        zoomControl: false,
        trackResize: false,
    });

    viewer.attributionControl.setPrefix(false);
    imageOverlay(image.src, bounds, {
        alt: image.alt,
        attribution: '<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">© OpenStreetMap contributors<span class="sr-only"> (opens in a new tab)</span></a>',
    }).addTo(viewer);

    zoomIn.addEventListener('click', () => {
        if (zoomIn.ariaDisabled !== 'true') {
            viewer.zoomIn();
        }
    });
    zoomOut.addEventListener('click', () => {
        if (zoomOut.ariaDisabled !== 'true') {
            viewer.zoomOut();
        }
    });
    reset.addEventListener('click', () => viewer.fitBounds(bounds));

    // Give Leaflet time to recognise a double tap or double click before panning.
    let pendingPan;
    const cancelPan = () => clearTimeout(pendingPan);

    viewer.on('click', ({ latlng }) => {
        cancelPan();
        pendingPan = setTimeout(() => {
            viewer.panTo(latlng, { animate: !window.matchMedia('(prefers-reduced-motion: reduce)').matches });
        }, 250);
    });
    viewer.on('dblclick movestart', cancelPan);
    dialog.addEventListener('close', cancelPan);

    // Keep keyboard focus on the button when it reaches a zoom limit.
    viewer.on('zoomend zoomlevelschange', () => {
        zoomIn.ariaDisabled = String(viewer.getZoom() >= viewer.getMaxZoom());
        zoomOut.ariaDisabled = String(viewer.getZoom() <= viewer.getMinZoom());
    });
}

// Wait for the dialog to have a size before fitting the image to the viewport.
new ResizeObserver(() => {
    if (!container.clientWidth || !container.clientHeight) {
        return;
    }

    if (!viewer) {
        initialiseMap();
    }

    // Let Leaflet measure both zoom levels without the previous viewport's limit.
    viewer.invalidateSize();
    viewer.setMinZoom(-Infinity);

    // Keep suburb names legible on phones by opening at least at half the image's native size.
    const openingZoom = Math.max(-1, viewer.getBoundsZoom(bounds, true));
    viewer.setView(bounds.getCenter(), openingZoom, { animate: false });
    viewer.setMinZoom(viewer.getBoundsZoom(bounds));
}).observe(container);
