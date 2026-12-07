<?php

declare(strict_types=1);

namespace App\Domain\Graph;

use RuntimeException;

/**
 * Thrown by Neo4jGraphAdapter::buildClient() and Neo4jWriter::buildClient()
 * when the graph driver is selected but not reachable — no URI configured,
 * or a real connection attempt fails. A plain RuntimeException before this
 * class existed could not be told apart from a programming error; GraphDrain
 * needs that distinction specifically, to tell "the environment is down,
 * retry the whole batch later" apart from "this one row is bad, dead-letter
 * it" (see GraphDrain::drain()).
 *
 * IS-A RuntimeException, so every existing catch(RuntimeException) /
 * catch(\Throwable) call site is unaffected by this class's introduction.
 */
final class GraphUnavailableException extends RuntimeException
{
}
