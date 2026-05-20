import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static values = { url: String };

    connect() {
        fetch(this.urlValue)
            .then(r => r.text())
            .then(html => { this.element.innerHTML = html; })
            .catch(() => {
                this.element.innerHTML =
                    '<p class="text-red-500 text-sm p-4">Failed to load — please refresh.</p>';
            });
    }
}
