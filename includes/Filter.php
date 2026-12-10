<?php

namespace SD;

use MediaWiki\MediaWikiServices;
use SD\Sql\PropertyTypeDbInfo;
use SD\Sql\SqlProvider;
use SMW\DIProperty;
use SMW\DIWikiPage;
use SMWDIUri;

/**
 * Defines a class, Filter, that holds the information in a filter.
 *
 * @author Yaron Koren
 */
class Filter {
	private string $name;
	private string $property;
	private ?string $propertyType;
	private ?string $category;
	private $requiredFilters;
	private ?string $int;
	private ?string $timePeriod;
	private $allowedValues;

	/**
	 * possible applied filters value
	 *
	 * @var array
	 */
	public $possible_applied_filters = [];
	private $propKey;

	public function __construct(
		DbService $db,
		$name, $property, $category, $requiredFilters, $int,
		$propertyType = null, $timePeriod = null, $allowedValues = null
	) {
		$this->name = $name;
		$this->property = $property;
		$this->category = $category;
		$this->requiredFilters = is_array( $requiredFilters )
			? $requiredFilters
			: ( $requiredFilters !== null ? [ $requiredFilters ] : [] );
		$this->int = $int;
		$this->propertyType = $propertyType;
		$this->timePeriod = $timePeriod;
		$this->allowedValues = $allowedValues;

		if ( $this->category !== null && $this->allowedValues === null ) {
			$this->allowedValues =
				$db->getCategoryChildren( $category, false, 5 );
		}
	}

	public function name() {
		return $this->name;
	}

	public function property() {
		return $this->property;
	}

	public function category() {
		return $this->category;
	}

	public function requiredFilters() {
		return $this->requiredFilters;
	}

	public function int() {
		return $this->int;
	}

	public function propertyType() {
		if ( $this->propertyType === null ) {
			$this->propertyType = $this->getPropertyType();
		}

		return $this->propertyType;
	}

	public function timePeriod() {
		if ( $this->timePeriod === null && $this->propertyType === 'date' ) {
			$this->timePeriod = $this->getTimePeriod();
		}

		return $this->timePeriod;
	}

	public function allowedValues() {
		return $this->allowedValues;
	}

	public function escapedProperty() {
		return SqlProvider::escapedProperty( $this->property() );
	}

	public function propKey() {
		return $this->propKey;
	}

	/**
	 * Gets an array of the possible time period values (e.g., years,
	 * months) for this filter, and, for each one,
	 * the number of pages that match that time period.
	 *
	 * @return PossibleFilterValues
	 */
	public function getTimePeriodValues(): PossibleFilterValues {
		$possible_dates = [];
		$property_value = $this->escapedProperty();
		$date_field = PropertyTypeDbInfo::dateField( $this->propertyType() );
		$dbw = MediaWikiServices::getInstance()
				->getDBLoadBalancer()
				->getMaintenanceConnectionRef( DB_PRIMARY );
		[ $yearValue, $monthValue, $dayValue ] = SqlProvider::getDateFunctions( $date_field );
		$fields = "$yearValue, $monthValue, $dayValue";
		$datesTable = $dbw->tableName( PropertyTypeDbInfo::tableName( $this->propertyType() ) );
		$idsTable = $dbw->tableName( Utils::getIDsTableName() );
		$tableName = $dbw->tableName( "semantic_drilldown_values" );
		$sql = <<<END
	SELECT $fields, count(*) AS matches
	FROM $tableName sdv
	JOIN $datesTable a ON sdv.id = a.s_id
	JOIN $idsTable p_ids ON a.p_id = p_ids.smw_id
	WHERE p_ids.smw_title = '$property_value'
	GROUP BY $fields
	ORDER BY $fields

END;
		// Additionally calculate earliest/latest date for default values of datepickers
		// from SD_BrowseData::printDateRangeInput().
		$min_date = '';
		$max_date = '';
		$min_date_padded = '';
		$max_date_padded = '';

		$res = $dbw->query( $sql, __METHOD__ );
		while ( $row = $res->fetchRow() ) {
			$timePeriod = $this->timePeriod();

			/*
				Some pages may have incomplete date (e.g. "February, 2019" or "2019" instead
				of the full year/month/day). In this case day/month may be 0
				and should be excluded from the filter that matches this particular page.

				E.g. a day filter for date "February 0, 2019" is replaced with a
				month filter "February, 2019". If month number is similarly 0, then it is replaced
				with year filter "2019".
				Note: if other pages have a full date, they will have a complete filter by day.
			*/
			if ( $timePeriod == 'day' && !$row[2] ) {
				$timePeriod = 'month';
			}

			if ( $timePeriod == 'month' && !$row[1] ) {
				$timePeriod = 'year';
			}

			$count = $row['matches'];

			if ( $timePeriod == 'day' ) {
				$date_string = Utils::monthToString( $row[1] ) . ' ' . $row[2] . ', ' . $row[0];
				$possible_dates[$date_string] = $count;
			} elseif ( $timePeriod == 'month' ) {
				$date_string = Utils::monthToString( $row[1] ) . ' ' . $row[0];
				$possible_dates[$date_string] = $count;
			} elseif ( $timePeriod == 'year' ) {
				$date_string = $row[0];
				$possible_dates[$date_string] = $count;
			} else {
				// if ( $this->timePeriod() == 'decade' )
				// Unfortunately, there's no SQL DECADE()
				// function - so we have to take these values,
				// which are grouped into year "buckets", and
				// re-group them into decade buckets.
				$year_string = $row[0];
				$start_of_decade = $year_string - ( $year_string % 10 );
				$end_of_decade = $start_of_decade + 9;
				$decade_string = $start_of_decade . ' - ' . $end_of_decade;
				if ( !array_key_exists( $decade_string, $possible_dates ) ) {
					$possible_dates[$decade_string] = $count;
				} else {
					$possible_dates[$decade_string] += $count;
				}
			}

			// For purposes of calculating earliest and latest dates,
			// assume missing day to be 1 and missing month to be January.
			$date = [
				'year' => $row[0],
				'month' => $row[1] ?? 0,
				'day' => $row[2] ?? 0
			];
			// YYYYMMDD, for comparing with previous min/max date
			$padded_date = sprintf( '%04d%02d%02d',
				$date['year'],
				$date['month'],
				$date['day']
			);

			if ( !$min_date || $padded_date < $min_date_padded ) {
				$min_date_padded = $padded_date;
				$min_date = $date;
			}

			if ( !$max_date || $padded_date > $max_date_padded ) {
				$max_date_padded = $padded_date;
				$max_date = $date;
			}
		}

		// If month/day are missing in $min_date/$max_date,
		// then set them to 1 January for $min_date and to 31 December for $max_date.
		if ( $min_date ) {
			// YYYY-MM-DD, as expected by Datepicked inputs.
			$min_date = sprintf( '%04d-%02d-%02d', $min_date['year'],
				$min_date['month'] ?: 1, $min_date['day'] ?: 1 );
		}

		if ( $max_date ) {
			$max_date = sprintf( '%04d-%02d-%02d', $max_date['year'],
				$max_date['month'] ?: 12, $max_date['day'] ?: 31 );
		}

		$possibleFilterValues = [];
		foreach ( $possible_dates as $date => $count ) {
			$possibleFilterValues[] = new PossibleFilterValue( $date, $count );
		}

		return new PossibleFilterValues( $possibleFilterValues, $min_date, $max_date );
	}

	/**
	 * Gets an array of all values that the property belonging to this
	 * filter has, and, for each one, the number of pages
	 * that match that value.
	 *
	 * @return PossibleFilterValues
	 */
	public function getAllValues(): PossibleFilterValues {
		$possible_values = [];
		$property_value = $this->escapedProperty();
		$dbw = MediaWikiServices::getInstance()
				->getDBLoadBalancer()
				->getMaintenanceConnectionRef( DB_PRIMARY );
		$property_table_name = $dbw->tableName( PropertyTypeDbInfo::tableName( $this->propertyType() ) );
		$revision_table_name = $dbw->tableName( 'revision' );
		$page_props_table_name = $dbw->tableName( 'page_props' );
		$value_field = PropertyTypeDbInfo::valueField( $this->propertyType() );
		$displaytitle = $this->propertyType === 'page' ? 'displaytitle.pp_value' : 'null';
		$smw_ids = $dbw->tableName( Utils::getIDsTableName() );
		$prop_ns = SMW_NS_PROPERTY;
		$tableName = $dbw->tableName( "semantic_drilldown_values" );
		$sql = <<<END
	SELECT $value_field as value, $displaytitle as displayTitle, count(DISTINCT sdv.id) as count 
	FROM $tableName sdv
	JOIN $property_table_name p ON sdv.id = p.s_id
END;
		if ( $this->propertyType === 'page' ) {
			$sql .= <<<END
	JOIN $smw_ids o_ids ON p.o_id = o_ids.smw_id
	LEFT JOIN $revision_table_name ON $revision_table_name.rev_id = o_ids.smw_rev
	LEFT JOIN $page_props_table_name displaytitle
		ON $revision_table_name.rev_page = displaytitle.pp_page AND displaytitle.pp_propname = 'displaytitle'
END;
		}
		if ( $this->propertyType === 'monolingual_text' ) {
			$sql .= <<<END
	JOIN smw_fpt_text fpt_text ON p.o_id = fpt_text.s_id
END;
		}

		$sql .= <<<END
	JOIN $smw_ids p_ids ON p.p_id = p_ids.smw_id
	WHERE ( p_ids.smw_title = '$property_value' OR p_ids.smw_title = '$this->propKey' )
	AND p_ids.smw_namespace = $prop_ns
	GROUP BY $value_field
	ORDER BY $value_field

END;
		$res = $dbw->query( $sql, __METHOD__ );
		while ( $row = $res->fetchRow() ) {
			$value_string = str_replace( '_', ' ', $row['value'] );
			// We check this here, and not in the SQL, because
			// for MySQL, 0 sometimes equals blank.
			if ( $value_string === '' ) {
				continue;
			}
			$possible_values[] = new PossibleFilterValue(
				$value_string, $row['count'], htmlspecialchars_decode( $row['displayTitle'] ?? '' )
			);
		}

		return new PossibleFilterValues( $possible_values );
	}

	private function getTimePeriod() {
		$dbw = MediaWikiServices::getInstance()
				->getDBLoadBalancer()
				->getMaintenanceConnectionRef( DB_PRIMARY );
		$property_value = $this->escapedProperty();
		$date_field = PropertyTypeDbInfo::dateField( $this->propertyType() );
		$datesTable = $dbw->tableName( PropertyTypeDbInfo::tableName( $this->propertyType() ) );
		$idsTable = $dbw->tableName( Utils::getIDsTableName() );
		$tableName = $dbw->tableName( "semantic_drilldown_values" );
		$sql = <<<END
	SELECT MIN($date_field), MAX($date_field)
	FROM $tableName sdv
	JOIN $datesTable a ON sdv.id = a.s_id
	JOIN $idsTable p_ids ON a.p_id = p_ids.smw_id
	WHERE p_ids.smw_title = '$property_value'

END;
		$res = $dbw->query( $sql, __METHOD__ );
		$row = $res->fetchRow();
		if ( $row[0] === null ) {
			return null;
		}
		// for sqlite
		$minDate = str_replace( '-', '/', $row[0] );
		$minDateParts = explode( '/', $minDate );
		if ( count( $minDateParts ) == 3 ) {
			[ $minYear, $minMonth, $minDay ] = $minDateParts;
		} else {
			$minYear = $minDateParts[0];
			$minMonth = $minDay = 0;
		}
		// for sqlite
		$maxDate = str_replace( '-', '/', $row[1] );
		$maxDateParts = explode( '/', $maxDate );
		if ( count( $maxDateParts ) == 3 ) {
			[ $maxYear, $maxMonth, $maxDay ] = $maxDateParts;
		} else {
			$maxYear = $maxDateParts[0];
			$maxMonth = $maxDay = 0;
		}
		$yearDifference = (int)$maxYear - (int)$minYear;
		$monthDifference = ( 12 * $yearDifference ) + ( (int)$maxMonth - (int)$minMonth );
		if ( $yearDifference > 30 ) {
			$timePeriod = 'decade';
		} elseif ( $yearDifference > 2 ) {
			$timePeriod = 'year';
		} elseif ( $monthDifference > 1 ) {
			$timePeriod = 'month';
		} else {
			$timePeriod = 'day';
		}

		return $timePeriod;
	}

	private function getPropertyType() {
		// Default the property type to "Page" (matching SMW's
		// default), in case there is no type set for this property.
		$propertyType = 'page';

		$store = smwfGetStore();
		$escapedProperty = $this->escapedProperty();
		$propPage = new DIWikiPage( $escapedProperty, SMW_NS_PROPERTY, '' );
		$datatypeLabels = smwfContLang()->getDatatypeLabels();
		$property = $this->property();

		// KnownTypeLabels
		$isKnownLabel = false;
		$typeValue = null;
		if ( in_array( $property, $datatypeLabels ) ) {
			$typeValue = $property;
			$isKnownLabel = true;
		} else {
			$types = $store->getPropertyValues( $propPage, new DIProperty( '_TYPE' ) );

			if ( count( $types ) > 0 ) {
				if ( $types[0] instanceof DIWikiPage ) {
					$typeValue = $types[0]->getDBkey();
				} elseif ( $types[0] instanceof SMWDIURI ) {
					// A bit inefficient, but it's the
					// simplest approach.
					$typeID = $types[0]->getFragment();
					if ( $typeID == '_str' && !array_key_exists( '_str', $datatypeLabels ) ) {
						$typeID = '_txt';
					}
					$typeValue = $datatypeLabels[$typeID];
				} else {
					$typeValue = $types[0]->getWikiValue();
				}
			}
		}

		$propKey = array_search( $typeValue, $datatypeLabels );

		if ( $propKey === false ) {
			// This should hopefully never get called.
			print "Error! Unsupported property type ($typeValue) for filter {$this->name}.";
			$this->propKey = '_wpg';
			return $propertyType;
		}

		// used to retrieve the value of
		// properties set with the label of a
		// predefined property, e.g. Email::email@test.com
		$this->propKey = $propKey;

		// @see https://github.com/SemanticMediaWiki/SemanticDrilldown/pull/62
		if ( $isKnownLabel && ( $propKey === '_rec' || $propKey === '_keyw' || $propKey === '_ref_rec' ) ) {
			return $propertyType;
		}

		// normalize as before
		$map = [
			'_wpg' => 'page',
			'_txt' => 'string',
			// _str stopped existing in SMW 1.9
			'_str' => 'string',
			'_cod' => 'code',
			'_boo' => 'boolean',
			'_num' => 'number',
			'_geo' => 'geographic_coord',
			'_tem' => 'temperature',
			'_dat' => 'date',
			'_ema' => 'email',
			'_uri' => 'URL',
			'_anu' => 'annotation_uri',
			'_tel' => 'telephone_number',
			'_rec' => 'record',
			'_qty' => 'quantity',
			'_mlt_rec' => 'monolingual_text',
			'_eid' => 'external_id',
			'_keyw' => 'keyword',
			'_ref_rec' => 'reference'
		];

		// propertyType
		return $map[$propKey];
	}
}
