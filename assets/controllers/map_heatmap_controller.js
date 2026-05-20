import { Controller } from '@hotwired/stimulus';

// Listens for circles created by @symfony/ux-leaflet-map bubbling up through
// this wrapper element and applies custom fillColor / fillOpacity from extra.
export default class extends Controller {
    connect() {
        this.element.addEventListener('ux:map:circle:after-create', (e) => {
            const { circle, definition } = e.detail;
            const extra = definition?.extra ?? {};
            if (extra.fillColor) {
                circle.setStyle({
                    fillColor:   extra.fillColor,
                    color:       extra.borderColor ?? extra.fillColor,
                    fillOpacity: extra.fillOpacity ?? 0.35,
                    weight:      extra.weight ?? 1,
                    opacity:     extra.opacity ?? 0.6,
                });
            }
        });
    }
}
