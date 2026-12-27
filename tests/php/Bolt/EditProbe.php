<?php

declare(strict_types=1);

namespace Tomvondracek\AiAlt\Tests\Bolt;

use Bolt\Entity\Content;
use Bolt\Security\ContentVoter;
use Closure;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * Has no opinion, but is there when Bolt decides whether a record may be edited: in the middle of the scan.
 */
final class EditProbe implements VoterInterface
{
    /** @var list<int> ids of the records, in the order of the first question */
    public array $records = [];

    /** @var (Closure(): void)|null */
    public ?Closure $onQuestion = null;

    /**
     * @param array<mixed> $attributes
     */
    public function vote(TokenInterface $token, mixed $subject, array $attributes, mixed $vote = null): int
    {
        if ($subject instanceof Content && $attributes === [ContentVoter::CONTENT_EDIT]) {
            if (! in_array((int) $subject->getId(), $this->records, true)) {
                $this->records[] = (int) $subject->getId();
            }
            if ($this->onQuestion !== null) {
                ($this->onQuestion)();
            }
        }

        return self::ACCESS_ABSTAIN;
    }
}
