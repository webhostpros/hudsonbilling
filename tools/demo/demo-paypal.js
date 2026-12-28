/* Stands in for PayPal in the demo. Pressing the button counts as an approved payment; nothing is charged. */
(() => {
  for (const [tag, label] of [['paypal-button', 'Pay with PayPal (demo)'], ['venmo-button', 'Pay with Venmo (demo)']]) {
    customElements.define(tag, class extends HTMLElement {
      connectedCallback() {
        this.textContent = label;
        this.tabIndex = 0;
        this.setAttribute('role', 'button');
        this.addEventListener('keydown', event => { if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); this.click(); } });
      }
    });
  }
  const session = options => ({
    async start(mode, order) {
      const buttons = document.querySelectorAll('paypal-button,venmo-button');
      buttons.forEach(button => button.setAttribute('aria-busy', 'true'));
      try {
        const { orderId } = await order;
        await options.onApprove({ orderId });
      } catch (error) {
        options.onError?.(error);
      } finally {
        buttons.forEach(button => button.removeAttribute('aria-busy'));
      }
    }
  });
  window.paypal = { createInstance: async () => ({
    findEligibleMethods: async () => ({ isEligible: () => true }),
    createPayPalOneTimePaymentSession: session,
    createVenmoOneTimePaymentSession: session
  }) };
})();
