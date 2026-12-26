<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3FilestorageDb\Tests\Support;

use DateTimeImmutable;
use Override;
use Psr\Http\Message\StreamInterface;
use Rasuvaeff\Yii3Filestorage\File;
use Rasuvaeff\Yii3Filestorage\Upload;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlAwareStorageInterface;
use Rasuvaeff\Yii3Filestorage\Url\ProxyUrlGeneratorInterface;

/**
 * An application's own decorator of the facade that hands `withProxyUrls()`
 * on, the way core's `ProxyUrlAwareStorageInterface` asks a decorator to.
 *
 * @internal
 */
final readonly class ProxyAwareForwardingStorage implements ProxyUrlAwareStorageInterface
{
    public function __construct(private ProxyUrlAwareStorageInterface $inner) {}

    #[Override]
    public function withProxyUrls(?ProxyUrlGeneratorInterface $proxyUrls): self
    {
        return new self($this->inner->withProxyUrls($proxyUrls));
    }

    #[Override]
    public function add(
        Upload $upload,
        ?string $groupName = null,
        ?string $storeName = null,
        ?string $description = null,
        array $metadata = [],
    ): File {
        return $this->inner->add($upload, $groupName, $storeName, $description, $metadata);
    }

    #[Override]
    public function find(string $id): ?File
    {
        return $this->inner->find($id);
    }

    #[Override]
    public function remove(string $id): bool
    {
        return $this->inner->remove($id);
    }

    #[Override]
    public function exists(File $file): bool
    {
        return $this->inner->exists($file);
    }

    #[Override]
    public function url(File $file): ?string
    {
        return $this->inner->url($file);
    }

    #[Override]
    public function temporaryUrl(File $file, DateTimeImmutable $expiresAt): ?string
    {
        return $this->inner->temporaryUrl($file, $expiresAt);
    }

    #[Override]
    public function urlFor(File $file, ?DateTimeImmutable $expiresAt = null): ?string
    {
        return $this->inner->urlFor($file, $expiresAt);
    }

    #[Override]
    public function stream(File $file): ?StreamInterface
    {
        return $this->inner->stream($file);
    }

    #[Override]
    public function content(File $file): ?string
    {
        return $this->inner->content($file);
    }
}
