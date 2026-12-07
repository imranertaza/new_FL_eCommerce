<?php

namespace App\Controllers\Admin;

use App\Controllers\BaseController;
use App\Libraries\Permission;
use CodeIgniter\HTTP\RedirectResponse;

class ThemeOthersSettings extends BaseController
{

    protected $validation;
    protected $session;
    protected $crop;
    protected $permission;
    private $module_name = 'Theme_settings';

    public function __construct()
    {
        $this->validation = \Config\Services::validation();
        $this->session = \Config\Services::session();
        $this->crop = \Config\Services::image();
        $this->permission = new Permission();
    }

    /**
     * @description This method provides header section one update
     * @return RedirectResponse
     */
    public function bannerTopContact(){
        return $this->updateBannerContact('banner_top_contact', 'banner_top_contact', 1351, 255);
    }

    public function bannerRightContact(){
        return $this->updateBannerContact('banner_right_contact', 'banner_right_contact', 570, 410);
    }

    public function bannerBottomContact(){
        return $this->updateBannerContact('banner_bottom_contact', 'banner_bottom_contact', 1116, 311);
    }

    /**
     * Validate, crop, and persist an uploaded contact banner image.
     */
    private function updateBannerContact(string $field, string $label, int $width, int $height): RedirectResponse
    {
        $file = $this->request->getFile($field);

        if ($file && $file->getError() !== UPLOAD_ERR_NO_FILE) {
            $fileError = null;
            if (!validateRequestFiles($this->request, [
                $field => ['label' => 'Banner Image', 'type' => 'image', 'max_size' => 5120],
            ], $fileError)) {
                $this->session->setFlashdata('message', '<div class="alert alert-danger alert-dismissible" role="alert">' . $fileError . ' <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>');
                return redirect()->to('theme_settings?sel=others_settings');
            }

            $target_dir = FCPATH . 'uploads/banner_contact/';

            if (!is_dir($target_dir)) {
                mkdir($target_dir, 0777, true);
            }

            $tempName = $file->getRandomName();
            $file->move($target_dir, $tempName);

            $finalName = 'contact_' . time() . '.jpg';

            $this->crop
                ->withFile($target_dir . $tempName)
                ->fit($width, $height, 'center')
                ->save($target_dir . $finalName);

            unlink($target_dir . $tempName);

            $data = [
                'value'    => $finalName,
                'alt_name' => $this->request->getPost('alt_name')
            ];
        } else {
            $data = [
                'alt_name' => $this->request->getPost('alt_name')
            ];
        }

        DB()->table('cc_theme_settings')
            ->where('label', $label)
            ->update($data);

        $this->session->setFlashdata('message', '<div class="alert alert-success alert-dismissible" role="alert">Banner Update Success <button type="button" class="close" data-dismiss="alert" aria-label="Close"><span aria-hidden="true">&times;</span></button></div>');
        return redirect()->to('theme_settings?sel=others_settings');
    }



}

