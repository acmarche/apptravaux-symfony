import {Controller} from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ["collectionContainer"]

    static values = {
        index: Number,
        prototype: String,
    }

    connect() {
        document
            .querySelectorAll('#dates li')
            .forEach((tag) => {
                this.addItemFormDeleteLink(tag)
            })
    }

    addCollectionElement(event) {
        const item = document.createElement('li');
        item.classList.add('list-group-item', 'd-flex', 'flex-row', 'align-items-center', 'gap-2')
        item.innerHTML = this.prototypeValue.replace(/__name__/g, this.indexValue);
        this.collectionContainerTarget.appendChild(item);
        this.indexValue++;
        this.addItemFormDeleteLink(item)
    }

    addItemFormDeleteLink = (item) => {
        const removeLink = document.createElement('button');
        removeLink.innerHTML = '<i class="ti ti-calendar-minus"></i>';
        removeLink.classList.add('btn', 'btn-danger', 'btn-sm');

        item.appendChild(removeLink);

        removeLink.addEventListener('click', (e) => {
            e.preventDefault();
            item.remove();
            // removal fires no change event, notify listeners (planning-employes)
            this.element.dispatchEvent(new Event('change', {bubbles: true}));
        })
    }

}
