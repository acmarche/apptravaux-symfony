import {Controller} from '@hotwired/stimulus';

/**
 * Keeps the employes autocomplete in sync with the category and dates
 * currently selected in the planning form.
 * Changing data-symfony--ux-autocomplete--autocomplete-url-value makes ux-autocomplete reset Tom Select,
 * so the next search uses the new filters.
 */
export default class extends Controller {
    static targets = ['category', 'dates', 'employes']

    static values = {
        url: String,
    }

    connect() {
        this.refresh()
    }

    refresh() {
        if (!this.hasEmployesTarget) {
            return
        }

        const params = new URLSearchParams()

        if (this.hasCategoryTarget && this.categoryTarget.value) {
            params.append('category', this.categoryTarget.value)
        }

        if (this.hasDatesTarget) {
            this.datesTarget
                .querySelectorAll('input[type="date"]')
                .forEach((input) => {
                    if (input.value) {
                        params.append('dates[]', input.value)
                    }
                })
        }

        const query = params.toString()
        const url = query ? `${this.urlValue}?${query}` : this.urlValue

        const attribute = 'data-symfony--ux-autocomplete--autocomplete-url-value'
        if (this.employesTarget.getAttribute(attribute) !== url) {
            this.employesTarget.setAttribute(attribute, url)
        }
    }
}
