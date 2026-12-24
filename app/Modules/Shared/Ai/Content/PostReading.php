<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Content;

/**
 * What PostAnswerReader made of one answer: the accepted value, or what is wrong with it (in English, for
 * the repair call); and the figures in an accepted value that a person has to read again.
 *
 * @template-covariant T of object
 */
final readonly class PostReading
{
    /**
     * @param  T|null  $value  null when there are problems
     * @param  list<string>  $problems
     * @param  list<PostFigure>  $figures
     */
    public function __construct(public ?object $value, public array $problems = [], public array $figures = []) {}

    /**
     * The figures worth a repair: those the customer's texts do not hold. A certificate they name is none.
     *
     * @return list<PostFigure>
     */
    public function invented(): array
    {
        return array_values(array_filter($this->figures, static fn (PostFigure $figure): bool => $figure->doubt === FigureDoubt::Invented));
    }

    /**
     * An answer that cannot be taken.
     *
     * @param  list<string>  $problems
     * @return self<never>
     */
    public static function refused(array $problems): self
    {
        /** @var self<never> $refused */
        $refused = new self(null, $problems);

        return $refused;
    }
}
