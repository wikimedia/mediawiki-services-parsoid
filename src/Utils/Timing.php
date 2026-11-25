<?php
declare( strict_types = 1 );

namespace Wikimedia\Parsoid\Utils;

use Wikimedia\Parsoid\Config\SiteConfig;

/**
 * A helper class to make it easier to compute timing metrics.
 */
class Timing {
	private ?int $startTime = null;
	private ?SiteConfig $siteConfig = null;
	private ?float $elapsed = null;
	private bool $isTime;

	private function __construct( ?object $configOrMetrics, ?float $elapsed = null, bool $isTime = true ) {
		if ( $configOrMetrics instanceof SiteConfig ) {
			$this->siteConfig = $configOrMetrics;
		}
		if ( $elapsed ) {
			$this->elapsed = $elapsed;
		} else {
			$this->startTime = hrtime( true );
		}
		$this->isTime = $isTime;
	}

	/**
	 * End this timing measurement, reporting it under the given `name`.
	 * @param ?string $name
	 * @param ?array $labels
	 * @return float Number of milliseconds reported
	 */
	public function end( ?string $name = null, ?array $labels = [] ): float {
		if ( $this->elapsed === null ) {
			// This is a real timer: Convert ns to ms
			$this->elapsed = ( hrtime( true ) - $this->startTime ) / 1e6;
		}
		if ( $this->siteConfig ) {
			// Note that observeTiming takes a value in *milliseconds*
			// despite the name of the metric ending in `_seconds`.

			// TODO Replace this with histogram when metric type is available
			// If metric doesn't observe time, scale by 1000 to work around the internal
			// scaling of statslib to convert ms to s.

			$observedValue = $this->isTime ? $this->elapsed : 1000 * $this->elapsed;
			$this->siteConfig->observeTiming( $name, $observedValue, $labels );
		}
		return $this->elapsed;
	}

	/**
	 * Start a timing measurement
	 * @param ?object $configOrMetrics
	 * @return Timing
	 */
	public static function start( ?object $configOrMetrics = null ): Timing {
		return new Timing( $configOrMetrics );
	}
}
