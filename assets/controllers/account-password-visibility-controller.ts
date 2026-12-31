import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ['input', 'button', 'showIcon', 'hideIcon'];
    declare readonly inputTarget: HTMLInputElement;
    declare readonly buttonTarget: HTMLButtonElement;
    declare readonly showIconTarget: HTMLElement;
    declare readonly hideIconTarget: HTMLElement;

    connect(): void {
        this.sync();
        this.element.setAttribute('data-zfacture-password-ready', 'true');
    }

    toggle(): void {
        this.inputTarget.type = this.inputTarget.type === 'password' ? 'text' : 'password';
        this.sync();
    }

    private sync(): void {
        const visible = this.inputTarget.type === 'text';
        this.buttonTarget.setAttribute('aria-pressed', String(visible));
        this.showIconTarget.classList.toggle('d-none', visible);
        this.hideIconTarget.classList.toggle('d-none', !visible);
    }
}
