<?= $this->extend('Theme/Theme_3/layout') ?>
<?= $this->section('content') ?>
<div class="main-container checkout" >
    <div class="container">
        <div class="row">
            <div class="col-md-6">
                <img src="<?php echo base_url()?>/assets/img/faild.svg" alt="success">
            </div>
            <div class="col-md-6 text-center align-self-center">
                <div class="message">
                    <img src="<?php echo base_url()?>/assets/img/fail.svg" alt="success">
                    <p class="fale-title">Failed ! </p>
                    <p class="suc-message"><?= esc(session()->getFlashdata('message') ?? 'Your order failed. Please try again.') ?></p>
                    <a href="<?php echo base_url()?>" class="btn bg-black text-white" style="width:175px;" ><img src="<?php echo base_url()?>/assets/img/aroue.svg" alt="success"> Back to home</a>
                </div>
            </div>
        </div>
    </div>
</div>
<?= $this->endSection() ?>
