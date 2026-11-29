<?php

namespace Pantono\Authentication\Event;

use Symfony\Component\HttpFoundation\Session\Session;

class PostTwoFactorLoginInitiatedEvent
{
    public function __construct(private Session $session)
    {
    }

    public function getSession(): Session
    {
        return $this->session;
    }
}