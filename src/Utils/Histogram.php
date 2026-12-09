<?php
declare( strict_types = 1 );

namespace Wikimedia\Parsoid\Utils;

use InvalidArgumentException;
use Wikimedia\Parsoid\Config\SiteConfig;

/**
 * Histogram class is a helper class that creates appropriate histogram buckets
 * for various metrics collected by Parsoid.
 *
 * New histogram metrics can be configured in the constructor.
 */
class Histogram {
	/** @var array */
	private array $parseSizeMetricsMeanSkip;

	private SiteConfig $siteConfig;

	public function __construct( SiteConfig $siteConfig ) {
		$this->siteConfig = $siteConfig;
		$this->parseSizeMetricsMeanSkip = [
			// FIXME: Should we rename this to "wt2html_total_seconds"
			'wt2html_parse_seconds' => [
				// Provide different buckets for different primary-label value.
				// wt & pageWithOldid are somewhat different use cases and there
				// is no need to mix metrics between the two use cases.
				// The 5x scale between the two is based on stats from end 2026.
				"buckets" => [
					"pageWithOldid" => [ 200, 500, 1000, 2000, 5000, 10000, 30000 ],
					"wt" => [ 40, 100, 200, 400, 1000, 2000, 6000 ],
					// TODO: add a "selectiveUpdate" option as well
					// "selectiveUpdate" => [ 100, 250, 500, 1000, 2000, 5000, 10000 ]
				]
			],
			'wt2html_size_input_bytes' => [
				"mean" => 5000,
				"skip" => 4
			],
			'wt2html_size_output_bytes' => [
				"mean" => 50000,
				"skip" => 4
			],
			'html2wt_total_seconds' => [
				// Provide different buckets for different primary-label value.
				// selser & noselser are entirely different usecases and we want
				// to keep them separate and won't have any real reason to compare
				// them against each other. As of end 2026, noselser reqs are 10x
				// selser reqs, and request sizes are also very different.
				"buckets" => [
					// For small HTML snippets (ex: in-VE edits, DiscussionTools )
					"noselser" => [ 10, 20, 50, 100, 200, 500, 1000 ],
					// Regular edits (5x the above)
					"selser" => [ 50, 100, 250, 500, 1000, 2500, 5000 ]
				]
			],
			// FIXME: this is actually chars, not bytes!
			'html2wt_size_input_bytes' => [
				"mean" => 17000,
				"skip" => 4
			],
			'html2wt_size_output_bytes' => [
				"mean" => 3500,
				"skip" => 4
			]
		];
	}

	public function observe( string $name, float $value, array $labels = [], ?string $primarySplit = null ): void {
		if ( !array_key_exists( $name, $this->parseSizeMetricsMeanSkip ) ) {
			throw new InvalidArgumentException( 'Unsupported metric: ' . $name );
		}

		$buckets = $this->parseSizeMetricsMeanSkip[$name]["buckets"] ?? null;
		if ( $buckets && $labels && $primarySplit ) {
			$buckets = $buckets[$labels[$primarySplit]];
		}
		if ( !$buckets ) {
			$mean = $this->parseSizeMetricsMeanSkip[$name]["mean"];
			$skip = $this->parseSizeMetricsMeanSkip[$name]["skip"];
			$buckets = $this->siteConfig->getHistogramBuckets( $mean, $skip );
		}
		$this->siteConfig->observeHistogram( $name, $value, $buckets, $labels );
	}
}
