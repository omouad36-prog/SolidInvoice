import { Controller } from '@hotwired/stimulus';

/**
 * Controller for payment method card selection
 * Handles visual selection and shows/hides capture online toggle based on payment method type
 *
 * @stimulusFetch lazy
 */
export default class PaymentMethodSelectController extends Controller<HTMLDivElement> {
    static targets: string[] = ['card', 'captureOnline'];

    declare cardTargets: HTMLLabelElement[];
    declare captureOnlineTarget: HTMLElement;
    declare hasCaptureOnlineTarget: boolean;

    connect(): void {
        // Initialize: check if any payment method is pre-selected
        this.updateCaptureOnlineVisibility();
    }

    /**
     * Called when a payment method card is selected
     */
    select(event: Event): void {
        const input = event.target as HTMLInputElement;
        const selectedCard = input.closest('.payment-method-card') as HTMLLabelElement;

        if (!selectedCard) {
            return;
        }

        this.updateCaptureOnlineVisibility();
    }

    /**
     * Shows or hides the capture online toggle based on the selected payment method
     */
    private updateCaptureOnlineVisibility(): void {
        if (!this.hasCaptureOnlineTarget) {
            return;
        }

        // Find the selected card
        const selectedCard = this.cardTargets.find(card => {
            const input = card.querySelector('input[type="radio"]') as HTMLInputElement;
            return input?.checked;
        });

        const captureInput = this.captureOnlineTarget.querySelector<HTMLInputElement>('input[type="checkbox"]');
        const isOffline = !selectedCard || selectedCard.dataset.offline === 'true';

        if (isOffline) {
            // A hidden checked input would still submit capture_online=1.
            // Offline payments must only be recorded, never captured online.
            this.captureOnlineTarget.classList.add('d-none');
            if (captureInput) {
                captureInput.checked = false;
                captureInput.disabled = true;
            }
        } else {
            this.captureOnlineTarget.classList.remove('d-none');
            if (captureInput?.disabled) {
                captureInput.disabled = false;
                captureInput.checked = true;
            }
        }
    }
}
