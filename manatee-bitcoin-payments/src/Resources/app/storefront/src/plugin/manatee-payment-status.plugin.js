export default class ManateePaymentStatusPlugin extends window.PluginBaseClass {
    static options = {
        pollInterval: 10000,
        retryInterval: 15000,
        maxRetryInterval: 120000,
    };

    init() {
        this.paymentReturn = this.el.closest('.manatee-payment-return') || this.el;
        this.statusText = this.el.querySelector('[data-manatee-status-text]');
        this.statusIndicator = this.el.querySelector('[data-manatee-status-indicator]');
        this.cancelledNotice = this.paymentReturn.querySelector('[data-manatee-order-cancelled-notice]');
        this.cancelledMessage = this.paymentReturn.querySelector('[data-manatee-order-cancelled-message]');
        this.confirmations = this.paymentReturn.querySelector('[data-manatee-confirmations]');
        this.txidLabel = this.paymentReturn.querySelector('[data-manatee-txid-label]');
        this.txidValue = this.paymentReturn.querySelector('[data-manatee-txid-value]');
        this.indicatorClasses = [
            'manatee-status-indicator-pending',
            'manatee-status-indicator-detected',
            'manatee-status-indicator-confirmed',
            'manatee-status-indicator-expired',
            'manatee-status-indicator-failed',
            'manatee-status-indicator-cancelled',
        ];
        this.retryDelay = this.options.retryInterval;
        this.pollUntil = Number.parseInt(this.el.dataset.pollUntil || '', 10) * 1000;

        if (!Number.isFinite(this.pollUntil)) {
            this.pollUntil = Date.now() + (2 * 60 * 60 * 1000);
        }

        if (!this.el.dataset.statusUrl) {
            return;
        }

        this.applyOrderCancellationNotice({
            status: this.el.dataset.status || 'pending',
            orderCancelledAfterPayment: this.el.dataset.orderCancelledAfterPayment === '1',
        });

        if (this.el.dataset.status === 'confirmed' && this.el.dataset.orderCancelledAfterPayment !== '1') {
            this.redirectToShopwareFinalize();
            return;
        }

        if (!this.isTerminal(this.el.dataset.status)) {
            this.schedulePoll(this.options.pollInterval);
        }
    }

    async pollStatus() {
        if (Date.now() >= this.pollUntil) {
            return;
        }

        try {
            const response = await fetch(this.el.dataset.statusUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                if (response.status >= 400 && response.status < 500) {
                    return;
                }

                throw new Error('Status request failed');
            }

            const data = await response.json();
            this.applyStatus(data);
            this.retryDelay = this.options.retryInterval;

            if (data.status === 'confirmed' && data.orderCancelledAfterPayment !== true) {
                this.redirectToShopwareFinalize();
                return;
            }

            if (data.isTerminal !== true) {
                this.schedulePoll(this.options.pollInterval);
            }
        } catch {
            this.schedulePoll(this.retryDelay);
            this.retryDelay = Math.min(this.retryDelay * 2, this.options.maxRetryInterval);
        }
    }

    schedulePoll(delay) {
        if (Date.now() + delay < this.pollUntil) {
            window.setTimeout(() => this.pollStatus(), delay);
        }
    }

    applyStatus(data) {
        const status = data.status || 'pending';
        const text = this.el.dataset[`${status}Text`];
        this.el.dataset.status = status;
        this.applyOrderCancellationNotice(data);

        if (this.statusText && text) {
            this.statusText.textContent = text;
        }

        if (this.statusIndicator) {
            this.indicatorClasses.forEach((className) => this.statusIndicator.classList.remove(className));
            this.statusIndicator.classList.add(`manatee-status-indicator-${status}`);
        }

        if (this.confirmations && data.confirmations !== null && data.confirmations !== undefined) {
            this.confirmations.textContent = String(data.confirmations);
        }

        if (data.txid && this.txidLabel && this.txidValue) {
            this.txidLabel.classList.remove('d-none');
            this.txidValue.classList.remove('d-none');
            this.txidValue.textContent = data.txid;
        }
    }

    applyOrderCancellationNotice(data) {
        if (!this.cancelledNotice || !this.cancelledMessage) {
            return false;
        }

        const status = data.status || 'pending';
        const orderCancelledAfterPayment = data.orderCancelledAfterPayment === true
            || (this.el.dataset.orderCancelledAfterPayment === '1' && ['detected', 'confirmed'].includes(status));
        const messageKey = status === 'confirmed'
            ? 'orderCancelledConfirmedText'
            : status === 'detected'
                ? 'orderCancelledDetectedText'
                : null;
        const message = messageKey ? this.el.dataset[messageKey] : '';

        if (!orderCancelledAfterPayment || !message) {
            this.cancelledNotice.hidden = true;
            return false;
        }

        this.cancelledMessage.textContent = message;
        this.cancelledNotice.hidden = false;
        return true;
    }

    redirectToShopwareFinalize() {
        if (this.el.dataset.finalizeUrl) {
            window.location.assign(this.el.dataset.finalizeUrl);
        }
    }

    isTerminal(status) {
        return ['confirmed', 'expired', 'failed', 'cancelled'].includes(status);
    }
}
