<?php

namespace SD;

use ALItem;
use ALRow;
use SMW\SQLStore\SQLStore;

/**
 * A class for static helper functions for Semantic Drilldown
 *
 * @author Yaron Koren
 */
class Utils {

	public static function setGlobalJSVariables( &$vars ) {
		global $wgScriptPath;
		$sdSkinsPath = "$wgScriptPath/extensions/SemanticDrilldown/skins";

		$vars['sdgDownArrowImage'] = "$sdSkinsPath/down-arrow.png";
		$vars['sdgRightArrowImage'] = "$sdSkinsPath/right-arrow.png";
		return true;
	}

	public static function monthToString( $month ) {
		if ( $month == 1 ) {
			return wfMessage( 'january' )->text();
		} elseif ( $month == 2 ) {
			return wfMessage( 'february' )->text();
		} elseif ( $month == 3 ) {
			return wfMessage( 'march' )->text();
		} elseif ( $month == 4 ) {
			return wfMessage( 'april' )->text();
		} elseif ( $month == 5 ) {
			// Needed to avoid using 3-letter abbreviation
			return wfMessage( 'may_long' )->text();
		} elseif ( $month == 6 ) {
			return wfMessage( 'june' )->text();
		} elseif ( $month == 7 ) {
			return wfMessage( 'july' )->text();
		} elseif ( $month == 8 ) {
			return wfMessage( 'august' )->text();
		} elseif ( $month == 9 ) {
			return wfMessage( 'september' )->text();
		} elseif ( $month == 10 ) {
			return wfMessage( 'october' )->text();
		} elseif ( $month == 11 ) {
			return wfMessage( 'november' )->text();
		} else {
			// if ($month == 12) {
			return wfMessage( 'december' )->text();
		}
	}

	public static function stringToMonth( $str ) {
		if ( $str == wfMessage( 'january' )->text() ) {
			return 1;
		} elseif ( $str == wfMessage( 'february' )->text() ) {
			return 2;
		} elseif ( $str == wfMessage( 'march' )->text() ) {
			return 3;
		} elseif ( $str == wfMessage( 'april' )->text() ) {
			return 4;
		} elseif ( $str == wfMessage( 'may_long' )->text() ) {
			return 5;
		} elseif ( $str == wfMessage( 'june' )->text() ) {
			return 6;
		} elseif ( $str == wfMessage( 'july' )->text() ) {
			return 7;
		} elseif ( $str == wfMessage( 'august' )->text() ) {
			return 8;
		} elseif ( $str == wfMessage( 'september' )->text() ) {
			return 9;
		} elseif ( $str == wfMessage( 'october' )->text() ) {
			return 10;
		} elseif ( $str == wfMessage( 'november' )->text() ) {
			return 11;
		} else {
			// if ($strmonth == wfMessage('december')->text()) {
			return 12;
		}
	}

	public static function booleanToString( $bool_value ) {
		$words_field_name = ( $bool_value == true ) ? 'smw_true_words' : 'smw_false_words';
		$words_array = explode( ',', wfMessage( $words_field_name )->inContentLanguage()->text() );
		// go with the value in the array that tends to be "yes" or
		// "no", which is the 3rd
		$index_of_word = 2;
		// capitalize first letter of word
		if ( count( $words_array ) > $index_of_word ) {
			$string_value = ucwords( $words_array[$index_of_word] );
		} elseif ( count( $words_array ) == 0 ) {
			// a safe value if no words are found
			$string_value = $bool_value;
		} else {
			$string_value = ucwords( $words_array[0] );
		}
		return $string_value;
	}

	/**
	 * Register __HIDEFROMDRILLDOWN__ and __SHOWINDRILLDOWN__ as behavior switches. Both
	 * the legacy parser and Parsoid then remove them from the page and store them in
	 * page_props under their IDs, which is where DbService looks for them.
	 *
	 * @param string[] &$doubleUnderscoreIDs
	 */
	public static function addDoubleUnderscoreIDs( array &$doubleUnderscoreIDs ) {
		$doubleUnderscoreIDs[] = 'hidefromdrilldown';
		$doubleUnderscoreIDs[] = 'showindrilldown';
	}

	/**
	 * Set the actual value of the magic words
	 *
	 * @return bool true or false
	 */
	public static function addMagicWordLanguage( &$magicWords, $langCode ) {
		$magicWords['hidefromdrilldown'] = [ 0, '__HIDEFROMDRILLDOWN__' ];
		$magicWords['showindrilldown'] = [ 0, '__SHOWINDRILLDOWN__' ];
		return true;
	}

	public static function getIDsTableName() {
		return SQLStore::ID_TABLE;
	}

	public static function getCategoryInstancesTableName() {
		return 'smw_fpt_inst';
	}

	public static function addToAdminLinks( &$admin_links_tree ) {
		$browse_search_section = $admin_links_tree->getSection( wfMessage( 'adminlinks_browsesearch' )->text() );
		$sd_row = new ALRow( 'sd' );
		$sd_row->addItem( ALItem::newFromSpecialPage( 'BrowseData' ) );
		$sd_name = wfMessage( 'specialpages-group-sd_group' )->text();
		$sd_docu_label = wfMessage( 'adminlinks_documentation', $sd_name )->text();
		$sd_row->addItem( ALItem::newFromExternalLink(
			"https://www.mediawiki.org/wiki/Extension:Semantic_Drilldown", $sd_docu_label
		) );

		$browse_search_section->addRow( $sd_row );

		return true;
	}

	/**
	 * Register extension unit tests with old versions of MediaWiki
	 *
	 * @param string[] &$paths
	 * @return bool
	 */
	public static function onUnitTestsList( &$paths ) {
		$paths[] = __DIR__ . '/../tests/phpunit';
		return true;
	}

	/**
	 * Escapes the given string
	 *
	 * @param string $val
	 * @return string
	 */
	public static function escapeString( $val ) {
		return htmlspecialchars( $val ?? '', ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Return a "nice" version of the value for a filter, if it's some
	 * special case like 'other', 'none', a boolean, etc.
	 */
	public static function getNiceFilterValue( string $propertyType, string $value ): string {
		$value = str_replace( '_', ' ', $value );
		// if it's boolean, display something nicer than "0" or "1"
		if ( $value === ' other' ) {
			return wfMessage( 'sd_browsedata_other' )->text();
		} elseif ( $value === ' none' ) {
			return wfMessage( 'sd_browsedata_none' )->text();
		} elseif ( $propertyType === 'boolean' ) {
			return self::booleanToString( $value );
		} elseif ( $propertyType === 'date' && strpos( $value, '//T' ) ) {
			return str_replace( '//T', '', $value );
		} else {
			return $value;
		}
	}

}
