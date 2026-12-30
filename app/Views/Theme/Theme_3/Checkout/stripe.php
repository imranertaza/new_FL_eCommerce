<?= $this->extend('Theme/Theme_3/layout') ?>
<?= $this->section('content') ?>
<div class="main-container checkout" >
    <!--    id="tableReload"-->
    <div class="container">
        <div class="row justify-content-center">
            <div class="col-4">
                <div class="card">
                    <div class="card-body">
                        <?php if (session()->getFlashdata('success')) : ?>
                            <div  style="color: green; border: 2px green solid; text-align: center; padding: 5px;margin-bottom: 10px;">  Payment Successful! </div>
                        <?php endif ?>
                        <form id="payment-form">
                            <label for="payment-element" class="mb-3">Payment details</label>
                            <br>
                            <div id="payment-element"></div>
                            <div id="payment-message" role="alert" class="text-danger mt-2"></div>
                            <button id="pay-btn" class="btn btn-success mt-3" type="submit" style="margin-top: 20px; width: 100%;padding: 7px;">Pay</button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
<?= $this->section('java_script') ?>
<script src="https://js.stripe.com/v3/" ></script>
<script>
    const stripe = Stripe("<?= esc($stripe_publishable_key, 'js') ?>");
    const elements = stripe.elements({clientSecret: "<?= esc($stripe_client_secret, 'js') ?>"});
    const paymentElement = elements.create('payment');
    paymentElement.mount('#payment-element');

    document.getElementById('payment-form').addEventListener('submit', async function(event) {
        event.preventDefault();
        const button = document.getElementById('pay-btn');
        const message = document.getElementById('payment-message');
        button.disabled = true;
        message.textContent = '';

        const result = await stripe.confirmPayment({
            elements,
            confirmParams: {return_url: "<?= esc(base_url('stripe_action'), 'js') ?>"},
            redirect: 'if_required'
        });

        if (result.error) {
            message.textContent = result.error.message || 'Payment could not be completed.';
            button.disabled = false;
            return;
        }

        window.location.href = "<?= esc(base_url('stripe_action'), 'js') ?>";
    });
</script>
<?= $this->endSection() ?>
