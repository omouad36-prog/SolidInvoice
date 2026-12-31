<?php

declare(strict_types=1);

namespace SolidInvoice\CoreBundle\Action\Storefront;

use DateTimeImmutable;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use SolidInvoice\CoreBundle\Entity\Storefront;
use SolidInvoice\CoreBundle\Entity\StorefrontRequest;
use SolidInvoice\CoreBundle\Enum\CompanyAccessStatus;
use SolidInvoice\CoreBundle\Service\ProductImageStorage;
use SolidInvoice\CoreBundle\Service\StorefrontProducts;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;

final class PublicPage extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly StorefrontProducts $catalogue,
        private readonly ProductImageStorage $images,
        #[Autowire(service: 'limiter.zfacture_storefront_ip')] private readonly RateLimiterFactory $ipLimiter,
        #[Autowire(service: 'limiter.zfacture_storefront_email')] private readonly RateLimiterFactory $emailLimiter,
    ) {
    }

    public function page(Request $request, string $slug): Response
    {
        $shop = $this->publishedShop($slug);
        $locale = $request->query->getString('lang') === 'en' ? 'en' : 'fr';
        $error = null;
        if ($request->isMethod('POST')) {
            if (! $this->isCsrfTokenValid('storefront_request_' . $shop->id, $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException();
            }
            $key = $request->request->getString('request_key');
            if (! preg_match('/^[a-f0-9]{32}$/D', $key)) {
                throw $this->createNotFoundException();
            }
            if ($this->em->getRepository(StorefrontRequest::class)->findOneBy(['storefront' => $shop, 'requestKey' => $key]) instanceof StorefrontRequest) {
                return $this->received($shop, $locale);
            }

            $email = mb_strtolower(trim($request->request->getString('email')));
            $name = trim($request->request->getString('name'));
            $phone = trim($request->request->getString('phone'));
            $details = trim($request->request->getString('details'));
            $kind = $request->request->getString('kind');
            $ip = hash('sha256', $request->getClientIp() ?? 'unknown');
            if (! $this->ipLimiter->create($ip)->consume()->isAccepted()) {
                $error = 'rate';
            } elseif (
                ! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 255 ||
                mb_strlen($name) < 2 || mb_strlen($name) > 125 ||
                mb_strlen($phone) > 64 || mb_strlen($details) > 2000
            ) {
                $error = 'invalid';
            } elseif (! $this->emailLimiter->create(hash('sha256', $shop->id . ':' . $email))->consume()->isAccepted()) {
                $error = 'rate';
            } else {
                $submission = new StorefrontRequest($shop, $key, $kind, $name, $email);
                $submission->phone = $phone;
                $submission->details = $details;
                if ($kind === 'product' && $shop->showsProducts()) {
                    $product = $this->catalogue->findPublished($shop, $request->request->getString('product_id'));
                    $quantity = filter_var($request->request->getString('quantity'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
                    if ($product === null || $quantity === false) {
                        $error = 'invalid';
                    } else {
                        $submission->quantity = $quantity;
                        $submission->productSnapshot = $this->catalogue->snapshot($product, $shop);
                    }
                } elseif ($kind === 'service' && $shop->showsServices()) {
                    $preferred = $request->request->getString('preferred_time');
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $preferred);
                    if ($date === false || $date->format('Y-m-d\TH:i') !== $preferred || $date->format('Y-m-d') < date('Y-m-d') || mb_strlen($details) < 3) {
                        $error = 'invalid';
                    } else {
                        $submission->preferredTime = $preferred;
                    }
                } else {
                    $error = 'invalid';
                }

                if ($error === null) {
                    try {
                        $this->em->persist($submission);
                        $this->em->flush();
                    } catch (UniqueConstraintViolationException) {
                        // Simultaneous replay of the same form key is idempotent.
                    }

                    return $this->received($shop, $locale);
                }
            }
        }

        $products = [];
        foreach ($this->catalogue->published($shop) as $product) {
            $price = (string) $product->getPrice()->toBigDecimal()->dividedBy(100, 2);
            $products[] = [
                'id' => $product->getId()?->toBase32(),
                'name' => $product->getName(),
                'description' => (string) $product->getDescription(),
                'size' => $product->getSize(),
                'colour' => $product->getColour(),
                'image' => $product->getImagePath() !== null,
                'price' => $locale === 'fr' ? str_replace('.', ',', $price) . ' $ CAD' : chr(36) . $price . ' CAD',
                'request_key' => bin2hex(random_bytes(16)),
            ];
        }

        $response = $this->render('@SolidInvoiceCore/Storefront/public.html.twig', [
            'shop' => $shop,
            'products' => $products,
            'locale' => $locale,
            'request_key' => bin2hex(random_bytes(16)),
            'error' => $error,
            'sent' => $request->isMethod('GET') && $request->query->getString('sent') === '1',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        return $response;
    }

    public function image(string $slug, string $id): Response
    {
        $shop = $this->publishedShop($slug);
        $product = $this->catalogue->findPublished($shop, $id);
        $path = $product === null ? null : $this->images->resolveForProduct($product, $shop->company->getId());
        if ($path === null) {
            throw $this->createNotFoundException();
        }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $this->images->contentTypeForPath($path));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function publishedShop(string $slug): Storefront
    {
        // This route never selects a tenant or loads the visitor's merchant session.
        $shop = $this->em->getRepository(Storefront::class)->findOneBy(['slug' => $slug, 'enabled' => true]);
        if (! $shop instanceof Storefront || $shop->company->getEffectiveAccessStatus() !== CompanyAccessStatus::Active) {
            throw $this->createNotFoundException();
        }

        return $shop;
    }

    private function received(Storefront $shop, string $locale): Response
    {
        return $this->redirectToRoute('_shop_public', ['slug' => $shop->slug, 'lang' => $locale, 'sent' => '1'], Response::HTTP_SEE_OTHER);
    }
}
 . $price . ' CAD',
                'request_key' => bin2hex(random_bytes(16)),
            ];
        }
        $response = $this->render('@SolidInvoiceCore/Storefront/public.html.twig', [
            'shop' => $shop,
            'products' => $this->catalogue->published($shop),
            'locale' => $locale,
            'request_key' => bin2hex(random_bytes(16)),
            'error' => $error,
            'sent' => $request->isMethod('GET') && $request->query->getString('sent') === '1',
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; img-src 'self' data:; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");

        return $response;
    }

    public function image(string $slug, string $id): Response
    {
        $shop = $this->publishedShop($slug);
        $product = $this->catalogue->findPublished($shop, $id);
        $path = $product === null ? null : $this->images->resolveForProduct($product, $shop->company->getId());
        if ($path === null) {
            throw $this->createNotFoundException();
        }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $this->images->contentTypeForPath($path));
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function publishedShop(string $slug): Storefront
    {
        // This route never selects a tenant or loads the visitor's merchant session.
        $shop = $this->em->getRepository(Storefront::class)->findOneBy(['slug' => $slug, 'enabled' => true]);
        if (! $shop instanceof Storefront || $shop->company->getEffectiveAccessStatus() !== CompanyAccessStatus::Active) {
            throw $this->createNotFoundException();
        }

        return $shop;
    }

    private function received(Storefront $shop, string $locale): Response
    {
        return $this->redirectToRoute('_shop_public', ['slug' => $shop->slug, 'lang' => $locale, 'sent' => '1'], Response::HTTP_SEE_OTHER);
    }
}
