<?php

namespace MediaWiki\Extension\KZChatbot;

use MediaWiki\MediaWikiServices;

class Slugs {
	/**
	 * Memoised merge of the defaults and the database overrides, so a request
	 * that asks for several slugs runs one SELECT rather than one per slug.
	 * Null means "not loaded", which is also how deleteSlug() invalidates it.
	 *
	 * The `= null` default matters: a typed static property declared without one
	 * is *uninitialized* rather than null, and reading it outside an isset()
	 * guard would be a fatal instead of a null.
	 *
	 * @var array|null of texts
	 */
	protected static ?array $slugsRaw = null;

	/**
	 * @param string $slugName
	 * @return bool
	 */
	public static function isValidSlugName( string $slugName ): bool {
		$slugs = self::getDefaultSlugs();
		return ( array_key_exists( $slugName, $slugs ) );
	}

	/**
	 * Get the list of slug keys that support limited formatting (bold and line breaks).
	 * This is the PHP-side source of truth for formatting support, used by the admin UI.
	 * Keep in sync with FORMATTED_SLUGS in resources/ext.KZChatbot.react/src/i18n/index.ts
	 * @return string[]
	 */
	public static function getFormattedSlugs(): array {
		return [ 'welcome_message' ];
	}

	/**
	 * Get the default slugs
	 * @return array
	 * @todo move these to MW i18n json format?
	 */
	public static function getDefaultSlugs(): array {
        // phpcs:disable Generic.Files.LineLength.TooLong
		return [
			'chat_icon' => 'כל שאלה',
			'chat_tip_link' => 'טיפים לניסוח שאלה טובה',
			'close_chat_icon' => 'סגירה',
			'open_chat_icon' => 'פתיחת הצ\'אטבוט',
			'dislike_follow_up_question' => 'תודה! נשמח לדעת למה',
			'dislike_free_text' => 'רוצה לפרט? זה יעזור לנו להשתפר',
			'like_follow_up_question' => 'תודה!',
			'like_free_text' => 'רוצה לפרט?',
			'feedback_free_text_disclaimer' => 'אין לשתף פרטים מזהים או מידע רגיש',
			'new_question_button' => 'שאלה חדשה',
			'new_question_filed' => 'שאלה חדשה',
			'new_question_hint' => 'הצ\'אט לא זוכר תשובות לשאלות קודמות. צריך לשאול מחדש.',
			'question_disclaimer' => 'אין לשתף פרטים מזהים או מידע רגיש',
			'question_field' => 'מה רצית לדעת?',
			'ranking_request' => 'האם התשובה עזרה לך?',
			'returning_links_title' => 'התשובה מבוססת AI. יש לבדוק את המידע המלא בדפים הבאים:',
			'returning_links_no_links' => 'התשובה מבוססת AI. יש לבדוק את המידע המלא באתר.',
			'returning_links_empty' => 'לא נמצאה תשובה לשאלה. אפשר לחפש את המידע באתר או לשאול שאלה חדשה.',
			'tc_link' => 'תנאי שימוש',
			'welcome_message' => 'שלום! הצ\'אט, שנמצא כרגע בהרצה, יעזור לך למצוא תשובות מתוך אתר \'כל זכות\' מהר ובקלות בעזרת בינה מלאכותית. אפשר לשאול כל שאלה על זכויות בשפה חופשית. כדאי לציין מאפיינים רלוונטיים כמו גיל ומצב משפחתי.',
			'feedback_character_limit' => 'ניתן להזין עד $1 תווים',
			'questions_daily_limit' => 'הגעת למכסת השאלות היומית. נשמח לראותך מחר.',
			'question_character_limit' => 'ניתן להזין עד $1 תווים',
			'banned_word_found' => 'אנא נסחו את השאלה מחדש.',
			'general_error' => 'אירעה שגיאה במערכת. אנא נסו שנית מאוחר יותר.',
			'read_only' => 'הצ\'אט לא זמין כרגע בגלל עבודות תחזוקה באתר. אפשר לנסות שוב בעוד זמן קצר.',
			'send_button' => 'שליחה',
			'chat_description' => 'שאלו את ה-AI שלנו',
			'by' => 'by',
			// Continuous conversation
			'chat_description_when_active_conversation' => 'המשיכו את השיחה',
			'new_conversation_button' => 'שיחה חדשה',
			'previous_conversations_button' => 'שיחות קודמות',
			'continue_conversation_placeholder' => 'המשך השיחה...',
			'continue_conversation_mode_title' => 'מצב המשך שיחה',
			'continue_conversation_mode_hint' => 'השיחה תמשיך מכאן עם ההקשר הקיים',
			'return_to_conversation_button' => 'חזרה לשיחה',
			'delete_history_button' => 'מחיקת היסטוריית השיחות',
			'delete_history_modal_title' => 'למחוק את היסטוריית השיחות?',
			'delete_history_modal_body' => 'כל היסטוריית הסשן תימחק לצמיתות ולא ניתן יהיה לשחזר אותה.',
			'delete_history_confirm' => 'מחיקה',
			'delete_history_cancel' => 'ביטול',
			'quota_reached_message' => 'כרגע ניתן לשאול מספר מוגבל של שאלות בכל שיחה. כדי להמשיך אפשר לפתוח שיחה חדשה.',
			'getting_answer' => 'מחפש תשובה...',
			'chat_disclaimer' => 'הצ\'אט יכול לטעות. \'כל זכות\' לא אחראית לנכונות התשובות.',
		];
        // phpcs:enable Generic.Files.LineLength.TooLong
	}

	/**
	 * Get a single slug text, without parameter replacement
	 * @param string $slugName
	 * @return string|null
	 */
	public static function getSlugRaw( string $slugName ): ?string {
		return self::getSlugsRaw()[$slugName] ?? null;
	}

	/**
	 * Get the final list of slugs, including overrides saved in the database
	 *
	 * @return array
	 */
	public static function getSlugsRaw(): array {
		if ( self::$slugsRaw === null ) {
			self::$slugsRaw = array_merge( self::getDefaultSlugs(), self::getSlugsFromDB() );
		}

		return self::$slugsRaw;
	}

	/**
	 * @param string $slug
	 * @return \Status Good (with embedded success message) on success; Fatal on unknown slug name
	 */
	public static function deleteSlug( string $slug ): \Status {
		// An override row can outlive the default it was named after: slugs get
		// renamed and retired, but nothing migrates or drops the rows saved under
		// the old keys. Special:KZChatbotSlugs lists those orphans and offers a
		// delete link for them, so validating against the current defaults alone
		// would reject the one operation that clears them up.
		if ( !self::isValidSlugName( $slug ) && !array_key_exists( $slug, self::getSlugsFromDB() ) ) {
			return \Status::newFatal( new \RawMessage( 'invalid slug name' ) );
		}

		// Reset the static cache, so it is refreshed next time
		self::$slugsRaw = null;

		$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		$dbw->delete(
			'kzchatbot_text',
			[ 'kzcbt_slug' => $slug ],
			__METHOD__
		);

		return \Status::newGood( [ 'kzchatbot-slugs-status-delete-success', $slug ] );
	}

	/**
	 * @param string $slug
	 * @param string $text
	 * @return \Status Good (with embedded success message) on success; Fatal on invalid slug name
	 */
	public static function saveSlug( string $slug, string $text ): \Status {
		if ( !self::isValidSlugName( $slug ) ) {
			return \Status::newFatal( new \RawMessage( 'invalid slug name' ) );
		}
		$defaultSlugs = self::getDefaultSlugs();
		if ( $text === $defaultSlugs[$slug] ) {
			// Text is identical to the default — remove any DB override and reset to default
			self::deleteSlug( $slug );
			return \Status::newGood( [ 'kzchatbot-slugs-status-reset-success', $slug ] );
		}
		$dbw = MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
		// Clear prior value if one exists.
		$dbw->upsert(
			'kzchatbot_text',
			[
				'kzcbt_slug' => $slug,
				'kzcbt_text' => $text,
			],
			'kzcbt_slug',
			[
				'kzcbt_text' => $text
			],
			__METHOD__
		);

		// Update the static cache
		if ( self::$slugsRaw !== null ) {
			self::$slugsRaw[$slug] = $text;
		}

		return \Status::newGood( [ 'kzchatbot-slugs-status-save-success', $slug ] );
	}

	/**
	 * This returns the slugs from self::getSlugs(), but replaced parameters with the real values
	 *
	 * @return array
	 */
	public static function getSlugs(): array {
		$slugs = self::getSlugsRaw();
		$settings = KZChatbot::getGeneralSettings();

		$slugs['feedback_character_limit'] = str_replace(
			'$1', $settings['feedback_character_limit'], $slugs['feedback_character_limit']
		);

		$slugs['question_character_limit'] = str_replace(
			'$1', $settings['question_character_limit'], $slugs['question_character_limit']
		);

		return $slugs;
	}

	/**
	 * @return array
	 */
	public static function getSlugsFromDB(): array {
		$dbr = MediaWikiServices::getInstance()->getConnectionProvider()->getReplicaDatabase();
		$res = $dbr->select(
			[ 'text' => 'kzchatbot_text' ],
			[ 'kzcbt_slug', 'kzcbt_text' ],
			[ '1=1' ],
			__METHOD__,
			[ 'kzcbt_slug' => 'ASC' ]
		);
		$slugs = [];
		for ( $slug = $res->fetchRow(); $slug; $slug = $res->fetchRow() ) {
			$slugs[$slug['kzcbt_slug']] = $slug['kzcbt_text'];
		}
		return $slugs;
	}

	/**
	 * Get a single slug text
	 * @param string $slugName
	 * @return string|null
	 */
	public static function getSlug( string $slugName ): ?string {
		$slugs = self::getSlugs();
		return $slugs[$slugName] ?? null;
	}
}
