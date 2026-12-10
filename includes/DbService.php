<?php

namespace SD;

use MediaWiki\Config\GlobalVarConfig;
use MediaWiki\Linker\LinksMigration;
use MediaWiki\MediaWikiServices;
use SD\Sql\PropertyTypeDbInfo;
use SD\Sql\SqlProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IResultWrapper;

class DbService {

	private ?IDatabase $dbw;
	private ?IDatabase $dbr;
	private LinksMigration $linksMigration;

	public function __construct( ?IDatabase $dbw, ?IDatabase $dbr ) {
		$this->dbw = $dbw;
		$this->dbr = $dbr;
		$this->linksMigration = MediaWikiServices::getInstance()->getLinksMigration();
	}

	/**
	 * The primary connection, for methods that need write access (e.g. temporary tables).
	 * Callers that only need read access, and may be constructed without a primary
	 * connection (see PageSchemas.php), must not go through this.
	 */
	private function primaryDb(): IDatabase {
		if ( $this->dbw === null ) {
			throw new \LogicException( __CLASS__ . ' was constructed without a primary DB connection' );
		}
		return $this->dbw;
	}

	/**
	 * Execute a (readonly) query to the replica connection
	 *
	 * @param string $sql
	 * @return bool|IResultWrapper
	 */
	public function query( string $sql ) {
		return $this->dbr->query( $sql, __METHOD__ );
	}

	/**
	 * Creates a temporary database table of values that match the current
	 * set of filters selected by the user - used for displaying
	 * all remaining filters
	 */
	public function createTempTable( $category, $subcategory, $subcategories, $applied_filters ) {
		$temporaryTableManager = new TemporaryTableManager( $this->primaryDb() );

		$tableName = $this->dbr->tableName( "semantic_drilldown_values" );
		$sql0 = "DROP TEMPORARY TABLE IF EXISTS $tableName;";
		$temporaryTableManager->queryWithAutoCommit( $sql0, __METHOD__ );

		// On MySQL 8 a separate CREATE INDEX commits the open transaction implicitly, even on a
		// temporary table, which breaks the next SAVEPOINT of a job (error 1305; MariaDB is not
		// affected). The index is therefore part of the table definition. Other backends do not
		// accept an inline INDEX clause and have transactional DDL, so they keep the separate
		// statement.
		$inlineIndex = $this->primaryDb()->getType() === 'mysql';
		$indexClause = $inlineIndex ? ', INDEX id_index ( id )' : '';
		$sql1 = "CREATE TEMPORARY TABLE $tableName ( id INT NOT NULL$indexClause )";
		$temporaryTableManager->queryWithAutoCommit( $sql1, __METHOD__ );

		if ( !$inlineIndex ) {
			$sql2 = "CREATE INDEX id_index ON $tableName ( id )";
			$temporaryTableManager->queryWithAutoCommit( $sql2, __METHOD__ );
		}

		$sql3 = "INSERT INTO $tableName SELECT ids.smw_id AS id\n";
		$sql3 .= SqlProvider::getSQLFromClause( $category, $subcategory, $subcategories, $applied_filters );
		$temporaryTableManager->queryWithAutoCommit( $sql3, __METHOD__ );
	}

	/**
	 * Creates a temporary database table, semantic_drilldown_filter_values,
	 * that holds every value held by any page in the wiki that matches
	 * the property associated with this filter. This table is useful
	 * both for speeding up later queries (at least, that's the hope)
	 * and for getting the set of 'None' values.
	 */
	public function createFilterValuesTempTable( $propertyType, $escaped_property, $propKey ) {
		$smw_ids = $this->dbr->tableName( Utils::getIDsTableName() );

		$valuesTable = $this->dbr->tableName( PropertyTypeDbInfo::tableName( $propertyType ) );
		$value_field = PropertyTypeDbInfo::valueField( $propertyType );

		$query_property = $escaped_property;

		$tableName = $this->dbr->tableName( "semantic_drilldown_filter_values" );
		$sql = <<<END
 	CREATE TEMPORARY TABLE $tableName
	AS SELECT $valuesTable.s_id AS id, $value_field AS value
	FROM $valuesTable
	JOIN $smw_ids p_ids ON $valuesTable.p_id = p_ids.smw_id

END;
		if ( $propertyType === 'page' ) {
			$sql .= "	JOIN $smw_ids o_ids ON $valuesTable.o_id = o_ids.smw_id\n";
		}

		if ( $propertyType === 'monolingual_text' ) {
			$sql .= "	JOIN smw_fpt_text fpt_text ON $valuesTable.o_id = fpt_text.s_id\n";
		}
		$sql .= "	WHERE ( p_ids.smw_title = '$query_property' OR p_ids.smw_title = '$propKey' )";

		$temporaryTableManager = new TemporaryTableManager( $this->primaryDb() );
		$temporaryTableManager->queryWithAutoCommit( $sql, __METHOD__ );
	}

	/**
	 * Deletes the temporary table.
	 */
	public function dropFilterValuesTempTable() {
		$tableName = $this->dbr->tableName( "semantic_drilldown_filter_values" );
		$sql = "DROP TEMPORARY TABLE $tableName";

		$temporaryTableManager = new TemporaryTableManager( $this->primaryDb() );
		$temporaryTableManager->queryWithAutoCommit( $sql, __METHOD__ );
	}

	/**
	 * Gets the number of pages matching both the currently-selected
	 * set of filters and either a new subcategory or a new filter.
	 */
	public function getNumResults( $subcategory, $subcategories, $new_filter = null ): int {
		$sql = "SELECT COUNT(DISTINCT sdv.id) ";
		if ( $new_filter ) {
			$sql .= SqlProvider::getSQLFromClauseForField( $new_filter );
		} else {
			$sql .= SqlProvider::getSQLFromClauseForCategory( $subcategory, $subcategories );
		}
		$res = $this->dbw->query( $sql, __METHOD__ );
		$row = $res->fetchRow();
		return (int)$row[0];
	}

	public function getCategoryChildren( $category_name, $get_categories, $levels ) {
		if ( $levels == 0 ) {
			return [];
		}
		$pages = [];
		$subcategories = [];

		// LinksMigration::getQueryInfo( 'categorylinks' ) is only available from MW 1.44+.
		// In MW 1.43 the categorylinks table is not yet in the migration mapping.
		$useLinktarget = false;
		if ( version_compare( MW_VERSION, '1.44', '>=' ) ) {
			$queryInfo = $this->linksMigration->getQueryInfo( 'categorylinks' );
			$useLinktarget = in_array( 'linktarget', $queryInfo['tables'], true );
		}

		$tables = [ 'categorylinks', 'page' ];
		$fields = [ 'page_title', 'page_namespace' ];
		$joinConds = [
			'page' => [
				'JOIN',
				[
					'cl_from = page_id'
				]
			]
		];

		if ( $useLinktarget ) {
			$tables[] = 'linktarget';
			$joinConds['linktarget'] = [
				'JOIN',
				[
					'categorylinks.cl_target_id = linktarget.lt_id',
					'linktarget.lt_namespace' => NS_CATEGORY,
				]
			];
		}

		if ( $get_categories ) {
			$conds = [ 'page_namespace' => NS_CATEGORY ];
		} else {
			$conds = [];
		}

		if ( $useLinktarget ) {
			$conds['linktarget.lt_title'] = str_replace( ' ', '_', $category_name );
		} else {
			$conds['cl_to'] = str_replace( ' ', '_', $category_name );
		}

		$res = $this->dbr->select(
			$tables,
			$fields,
			$conds,
			__METHOD__,
			[
				'ORDER BY' => 'cl_sortkey',
			],
			$joinConds
		);

		foreach ( $res as $row ) {
			if ( $get_categories ) {
				$subcategories[] = $row->page_title;
				$pages[] = $row->page_title;
			} else {
				if ( $row->page_namespace == NS_CATEGORY ) {
					$subcategories[] = $row->page_title;
				} else {
					$pages[] = $row->page_title;
				}
			}
		}
		foreach ( $subcategories as $subcategory ) {
			$pages = array_merge( $pages, $this->getCategoryChildren( $subcategory, $get_categories, $levels - 1 ) );
		}
		return $pages;
	}

	/**
	 * Returns the list of categories that will show up in the
	 * header/sidebar of the 'BrowseData' special page.
	 *
	 * @return array
	 */
	public function getCategoriesForBrowsing() {
		if ( ( new GlobalVarConfig( 'sdg' ) )->get( 'HideCategoriesByDefault' ) ) {
			return $this->getOnlyExplicitlyShownCategories();
		} else {
			return $this->getTopLevelCategories();
		}
	}

	/**
	 * Gets the list of names of only those categories in the wiki
	 * that have a __SHOWINDRILLDOWN__ declaration on their page.
	 *
	 * @return array
	 */
	private function getOnlyExplicitlyShownCategories() {
		$shown_cats = [];

		$res = $this->dbr->select(
			[ 'p' => 'page', 'pp' => 'page_props' ],
			'p.page_title',
			[
				'p.page_namespace' => NS_CATEGORY,
				'pp.pp_propname' => 'showindrilldown',
				'pp.pp_value' => 'y'
			],
			self::class . '::getOnlyExplicitlyShownCategories',
			[ 'ORDER BY' => 'p.page_title' ],
			[ 'pp' => [ 'JOIN', 'p.page_id = pp.pp_page' ] ]
		);

		foreach ( $res as $row ) {
			$shown_cats[] = str_replace( '_', ' ', $row->page_title );
		}

		return $shown_cats;
	}

	/**
	 * Gets a list of the names of all categories in the wiki that aren't
	 * children of some other category - this list additionally includes,
	 * and excludes, categories that are manually set with
	 * 'SHOWINDRILLDOWN' and 'HIDEFROMDRILLDOWN', respectively.
	 *
	 * @return array
	 */
	public function getTopLevelCategories() {
		// LinksMigration::getQueryInfo( 'categorylinks' ) is only available from MW 1.44+.
		// In MW 1.43 the categorylinks table is not yet in the migration mapping.
		$useLinktarget = false;
		if ( version_compare( MW_VERSION, '1.44', '>=' ) ) {
			$queryInfo = $this->linksMigration->getQueryInfo( 'categorylinks' );
			$useLinktarget = in_array( 'linktarget', $queryInfo['tables'], true );
		}

		$categories = [];

		if ( $useLinktarget ) {
			$res = $this->dbr->select(
				[ 'page', 'categorylinks', 'linktarget' ],
				'page_title',
				[
					'page_namespace' => NS_CATEGORY,
					'linktarget.lt_title' => null,
				],
				__METHOD__,
				[],
				[
					'categorylinks' => [
						'LEFT OUTER JOIN',
						[
							'page_id = categorylinks.cl_from'
						]
					],
					'linktarget' => [
						'LEFT OUTER JOIN',
						[
							'categorylinks.cl_target_id = linktarget.lt_id',
							'linktarget.lt_namespace' => NS_CATEGORY,
						]
					],
				]
			);
		} else {
			$res = $this->dbr->select(
				[ 'page', 'categorylinks' ],
				'page_title',
				[
					'page_namespace' => NS_CATEGORY,
					'cl_to' => null,
				],
				__METHOD__,
				[],
				[
					'categorylinks' => [
						'LEFT OUTER JOIN',
						[
							'page_id = cl_from'
						]
					],
				]
			);
		}

		foreach ( $res as $row ) {
			$categories[] = str_replace( '_', ' ', $row->page_title );
		}

		// get 'hide' and 'show' categories
		$hidden_cats = $shown_cats = [];
		$res2 = $this->dbr->select(
			[ 'page', 'page_props' ],
			[ 'page_title', 'pp_propname' ],
			[
				'page_namespace' => NS_CATEGORY,
				'pp_propname' => [ 'hidefromdrilldown', 'showindrilldown' ],
				'pp_value' => 'y',
			],
			__METHOD__,
			[],
			[
				'page_props' => [
					'JOIN',
					[
						'page_id = pp_page'
					]
				],
			]
		);
		foreach ( $res2 as $row ) {
			if ( $row->pp_propname == 'hidefromdrilldown' ) {
				$hidden_cats[] = str_replace( '_', ' ', $row->page_title );
			} else {
				$shown_cats[] = str_replace( '_', ' ', $row->page_title );
			}
		}
		$categories = array_merge( $categories, $shown_cats );
		foreach ( $hidden_cats as $hidden_cat ) {
			foreach ( $categories as $i => $cat ) {
				if ( $cat == $hidden_cat ) {
					unset( $categories[$i] );
				}
			}
		}
		sort( $categories );
		// This shouldn't be necessary, but sometimes it is, due
		// to faulty storage in either MW or SMW.
		$categories = array_unique( $categories );
		return $categories;
	}

}
