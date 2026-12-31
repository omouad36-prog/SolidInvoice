<?php

declare(strict_types=1);

namespace SolidInvoice\QuoteBundle\Action;

use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Company\CompanySelector;
use SolidInvoice\QuoteBundle\Entity\Quote;
use SolidInvoice\QuoteBundle\Model\Graph;
use SolidInvoice\QuoteBundle\Security\QuoteResponseToken;
use SolidInvoice\QuoteBundle\Service\QuoteDecisionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Ulid;

final class PublicQuoteResponse extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly CompanySelector $selector,
        private readonly QuoteResponseToken $tokens,
        private readonly QuoteDecisionService $decisions,
        private readonly LocaleSwitcher $localeSwitcher,
        #[Autowire(service: 'limiter.zfacture_quote_response_ip')] private readonly RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.zfacture_quote_response_token')] private readonly RateLimiterFactory $tokenLimiter,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $locale = $request->query->getString('lang') === 'en' ? 'en' : 'fr';
        if (! $request->isMethod('POST')) {
            return $this->page($locale, ['stage' => 'open']);
        }
        if (! $this->isCsrfTokenValid('quote_response', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
        $token = $request->request->getString('token');
        if (! $this->ipLimiter->create(hash('sha256', $request->getClientIp() ?? 'unknown'))->consume()->isAccepted()) {
            return $this->page($locale, ['stage' => 'unavailable']);
        }
        $payload = $this->tokens->verify($token);
        if ($payload === null || ! $this->tokenLimiter->create(hash('sha256', $token))->consume()->isAccepted()) {
            return $this->page($locale, ['stage' => 'unavailable']);
        }
        $locale = $payload['locale'];
        $previous = $this->selector->getCompany();
        try {
            $this->selector->reset();
            $this->selector->switchCompany(Ulid::fromString($payload['company']));
            $quote = $this->em->getRepository(Quote::class)->find(Ulid::fromString($payload['q']));
            if (! $quote instanceof Quote || ! $quote->getCompany()->allowsCommercialOperations('1') || $this->tokens->matches($quote, $payload) === null) {
                return $this->page($locale, ['stage' => 'unavailable']);
            }
            $intent = $request->request->getString('intent');
            if ($intent === 'review') {
                return $this->page($locale, ['stage' => 'review', 'quote' => $quote, 'token' => $token, 'expires' => $payload['exp']]);
            }
            if (! in_array($intent, [Graph::TRANSITION_ACCEPT, Graph::TRANSITION_DECLINE], true)
                || ! $this->decisions->decide($quote, $intent, $payload)) {
                return $this->page($locale, ['stage' => 'unavailable']);
            }
            return $this->page($locale, ['stage' => $intent === Graph::TRANSITION_ACCEPT ? 'accepted' : 'declined']);
        } finally {
            $this->selector->reset();
            if ($previous instanceof Ulid) {
                $this->selector->switchCompany($previous);
            }
        }
    }

    private function page(string $locale, array $data): Response
    {
        $previous = $this->localeSwitcher->getLocale();
        try {
            $this->localeSwitcher->setLocale($locale);
            $nonce = base64_encode(random_bytes(18));
            $response = $this->render('@SolidInvoiceQuote/Default/public_response.html.twig', $data + ['locale' => $locale, 'nonce' => $nonce]);
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
            $response->headers->set('Cache-Control', 'private, no-store');
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
            return $response;
        } finally {
            $this->localeSwitcher->setLocale($previous);
        }
    }
}
