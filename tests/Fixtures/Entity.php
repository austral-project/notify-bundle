<?php

/*
 * This file is part of the Austral Notify Bundle package.
 *
 * (c) Austral <support@austral.dev>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Austral\NotifyBundle\Tests\Fixtures;

/**
 * Entity of the admin with an id (cleared by Doctrine after a deletion).
 */
final class Entity
{
  /**
   * Entity constructor
   *
   * @param string|null $id
   */
  public function __construct(public ?string $id = null)
  {
  }

  /**
   * getId
   *
   * @return string|null
   */
  public function getId(): ?string
  {
    return $this->id;
  }
}
