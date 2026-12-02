<?php

namespace App\Filters;

use CodeIgniter\Filters\FilterInterface;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\RequestInterface;
use CodeIgniter\HTTP\ResponseInterface;
use Config\Services;

class AdminAuth implements FilterInterface
{
    /**
     * Validate that the incoming request has an authenticated admin session.
     *
     * @param list<string>|null $arguments
     *
     * @return ResponseInterface|void
     */
    public function before(RequestInterface $request, $arguments = null)
    {
        if (! $this->isAdminLoggedIn()) {
            if ($request instanceof IncomingRequest && $request->isAJAX()) {
                return Services::response()
                    ->setStatusCode(401)
                    ->setJSON([
                        'status'  => 'error',
                        'message' => 'Unauthorized',
                    ]);
            }

            return redirect()->to(site_url('admin'));
        }
    }

    /**
     * Check whether an admin user is logged in.
     */
    protected function isAdminLoggedIn(): bool
    {
        helper('Global');

        return checkAdminLogin();
    }

    /**
     * @param list<string>|null $arguments
     *
     * @return void
     */
    public function after(RequestInterface $request, ResponseInterface $response, $arguments = null)
    {
        // No post-processing required.
    }
}
