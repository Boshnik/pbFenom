<?php
declare(strict_types=1);

namespace pbFenom;

use Countable;
use Iterator;

class RangeIterator implements Iterator, Countable
{

    public int $current;
    public int $index = 0;
    public int $min;
    public int $max;
    public int $step;

    public function __construct(int $min, int $max, int $step = 1)
    {
        $this->min = $min;
        $this->max = $max;
        $this->setStep($step);
    }

    /**
     * @param int $step
     * @return $this
     */
    public function setStep(int $step): static
    {
        if($step > 0) {
            $this->current = min($this->min, $this->max);
        } elseif($step < 0) {
            $this->current = max($this->min, $this->max);
        } else {
            // a zero step means one jump from min to max. When min == max that jump
            // is zero too and next() never left the element: `1..1|range:0` looped
            // forever. Step over it instead, so the range yields its one element.
            $step = ($this->max - $this->min) ?: 1;
            $this->current = $this->min;
        }
        $this->step = $step;
        return $this;
    }

    /**
     * Return the current element
     */
    public function current(): mixed
    {
        return $this->current;
    }

    /**
     * Move forward to next element
     */
    public function next(): void
    {
        $this->current += $this->step;
        $this->index++;
    }

    /**
     * Return the key of the current element
     * @return mixed
     */
    public function key(): mixed
    {
        return $this->index;
    }

    /**
     * Checks if current position is valid
     * @return bool
     */
    public function valid(): bool
    {
        return $this->current >= $this->min && $this->current <= $this->max;
    }

    /**
     * Rewind the Iterator to the first element
     */
    public function rewind(): void
    {
        if($this->step > 0) {
            $this->current = min($this->min, $this->max);
        } else {
            $this->current = max($this->min, $this->max);
        }
        $this->index = 0;
    }

    /**
     * Count elements of an object
     */
    public function count(): int
    {
        if ($this->min > $this->max) {
            return 0; // valid() never holds: 5..1 is an empty range
        }
        // the first element is min (step > 0) or max (step < 0), then one every |step|.
        // setStep() never leaves a zero step, but $step is public; don't divide by it.
        // Plain division, not intdiv(): max - min may overflow to float.
        return (int)(($this->max - $this->min) / (abs($this->step) ?: 1)) + 1;
    }

    /**
     * @return string
     */
    public function __toString()
    {
        return "[".implode(", ", range($this->min, $this->max, $this->step))."]";
    }
}