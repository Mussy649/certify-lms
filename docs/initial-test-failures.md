# CertifyLMS｜初期テスト失敗一覧

## 1. 記録の目的

既存の失敗と新たな回帰を区別するため、初回実行時の失敗をログの詳細欄に現れた順に記録する。修正後もこの一覧は初回の履歴として固定する。

## 2. 初回テストの実行環境

- 実施日：2026年12月25日
- 初期コミット：`c2d52e7f3781ca5462bdd4ff44c4a30afc02097c`
- Laravel Sail、PHP 8.5.13、Laravel 10.50.2、PHPUnit 10.5.63
- テスト用DB：MySQL 8.4 の `testing`
- 実行コマンド：初回ログにコマンドの記録がなく、呼び出し方法とオプションは未確認。

## 3. 初回テスト結果

| 項目 | 結果 |
| --- | ---: |
| テスト総数 | 1,192件 |
| 成功 | 1,127件 |
| 失敗表示 | 65件 |
| Unit失敗 | 13件 |
| Feature失敗 | 52件 |
| Assertions | 2,328件 |
| 実行時間 | 74.45秒 |

失敗詳細はいずれもアサーションの不一致を示していたため、Failure相当65件、Error相当0件と判定した。これはログに基づく分類であり、PHPUnitの機械可読な結果ファイルによる正式集計ではない。

失敗行のリンクは初期コミットのテストコードを指す。要約の「→」は期待値から実際の値への対応を示す。根本原因は未調査。データセット名はコード上の表記を使い、該当しない場合は「—」とした。

## 4. Unitテスト失敗一覧（13件）

テストクラスの先頭に `Tests\Unit\` を補うと完全修飾クラス名になる。

| No. | テストクラス | 正式メソッド名 | データセット名 | 失敗行 | 失敗内容の要約 |
| ---: | --- | --- | --- | ---: | --- |
| 1 | `Http\Requests\MockExam\StoreRequestTest` | `test_validation_fails` | `passing_score 101 で 422` | [65](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Http/Requests/MockExam/StoreRequestTest.php#L65) | HTTP 422 → 302 |
| 2 | `Http\Requests\MockExam\UpdateRequestTest` | `test_fails_for_invalid_field` | `passing_score 101 で エラー` | [43](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Http/Requests/MockExam/UpdateRequestTest.php#L43) | 入力検証：失敗 → 通過 |
| 3 | `Mail\InvitationMailTest` | `test_mailable_implements_should_queue_for_async_delivery` | — | [96](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Mail/InvitationMailTest.php#L96) | ShouldQueue 実装を期待 → 未実装 |
| 4 | `Models\EnrollmentTest` | `test_scope_for_user_coach_returns_only_assigned_certifications` | — | [180](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Models/EnrollmentTest.php#L180) | 受講登録：1件 → 2件 |
| 5 | `Policies\ChapterPolicyTest` | `test_coach_can_manage_only_assigned_certification` | — | [60](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Policies/ChapterPolicyTest.php#L60) | 更新権限：true → false |
| 6 | `Policies\PartPolicyTest` | `test_coach_assigned_only` | — | [54](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Policies/PartPolicyTest.php#L54) | 更新権限：true → false |
| 7 | `Policies\QuestionCategoryPolicyTest` | `test_coach_can_manage_only_assigned_certification` | — | [58](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Policies/QuestionCategoryPolicyTest.php#L58) | 更新権限：true → false |
| 8 | `Policies\SectionImagePolicyTest` | `test_coach_only_for_assigned_certification` | — | [59](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Policies/SectionImagePolicyTest.php#L59) | 作成権限：true → false |
| 9 | `Policies\SectionPolicyTest` | `test_coach_can_manage_assigned_certification` | — | [71](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Policies/SectionPolicyTest.php#L71) | 更新権限：true → false |
| 10 | `Policies\SectionQuestionPolicyTest` | `test_coach_assigned_only` | — | [92](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Policies/SectionQuestionPolicyTest.php#L92) | 更新権限：true → false |
| 11 | `Services\ChatUnreadCountServiceTest` | `test_message_count_in_room_excludes_own_and_pre_read` | — | [48](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Services/ChatUnreadCountServiceTest.php#L48) | メッセージ数：2 → 3 |
| 12 | `Services\ChatUnreadCountServiceTest` | `test_message_counts_by_room_returns_keyed_array_with_own_and_pre_read_excluded` | — | [117](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Services/ChatUnreadCountServiceTest.php#L117) | メッセージ数：2 → 3 |
| 13 | `Services\TermJudgementServiceTest` | `test_returns_basic_learning_when_only_canceled_session_exists` | — | [55](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Unit/Services/TermJudgementServiceTest.php#L55) | BasicLearning → MockPractice |

## 5. Featureテスト失敗一覧（52件）

テストクラスの先頭に `Tests\Feature\` を補うと完全修飾クラス名になる。

| No. | テストクラス | 正式メソッド名 | データセット名 | 失敗行 | 失敗内容の要約 |
| ---: | --- | --- | --- | ---: | --- |
| 14 | `Auth\OnboardingTest` | `test_store_updates_existing_invited_user_to_in_progress` | — | [162](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Auth/OnboardingTest.php#L162) | 利用者：in_progress → invited |
| 15 | `Auth\OnboardingTest` | `test_store_marks_invitation_accepted_and_auto_logs_in` | — | [203](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Auth/OnboardingTest.php#L203) | 招待：accepted → pending |
| 16 | `Auth\OnboardingTest` | `test_store_rejects_mismatched_password_confirmation` | — | [268](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Auth/OnboardingTest.php#L268) | セッションの `errors`：あり → なし |
| 17 | `Auth\OnboardingTest` | `test_store_saves_meeting_url_for_coach_onboarding` | — | [318](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Auth/OnboardingTest.php#L318) | 利用者：in_progress → invited |
| 18 | `Auth\OnboardingTest` | `test_store_does_not_require_meeting_url_for_student_invitation` | — | [336](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Auth/OnboardingTest.php#L336) | 利用者：in_progress → invited |
| 19 | `Commands\ScheduleCommandChunkTest` | `test_graduate_expired_users_processes_all_records_across_chunks` | — | [41](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Commands/ScheduleCommandChunkTest.php#L41) | 処理件数：150件 → 100件 |
| 20 | `Commands\ScheduleCommandChunkTest` | `test_fail_expired_enrollments_processes_all_records_across_chunks` | — | [55](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Commands/ScheduleCommandChunkTest.php#L55) | 処理件数：150件 → 100件 |
| 21 | `Commands\ScheduleCommandChunkTest` | `test_auto_complete_meetings_processes_all_records_across_chunks` | — | [79](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Commands/ScheduleCommandChunkTest.php#L79) | 処理件数：150件 → 100件 |
| 22 | `Http\Certification\IndexTest` | `test_status_filter_returns_only_matching_status` | — | [85](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Certification/IndexTest.php#L85) | Published One：表示 → なし |
| 23 | `Http\CertificationCatalog\IndexTest` | `test_graduated_student_is_forbidden` | — | [39](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/CertificationCatalog/IndexTest.php#L39) | HTTP 403 → 200 |
| 24 | `Http\CertificationCatalog\ShowTest` | `test_graduated_student_is_forbidden_by_middleware` | — | [54](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/CertificationCatalog/ShowTest.php#L54) | HTTP 403 → 200 |
| 25 | `Http\CertificationCategory\DestroyTest` | `test_admin_can_soft_delete_unused_category` | — | [25](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/CertificationCategory/DestroyTest.php#L25) | セッションの `success`：あり → なし |
| 26 | `Http\Chapter\ShowTest` | `test_sections_are_listed_in_order_ascending` | — | [40](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Chapter/ShowTest.php#L40) | order：1, 2, 3 → 3, 1, 2 |
| 27 | `Http\Chat\EnsureActiveLearningTest` | `test_graduated_student_forbidden_on_index` | — | [25](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Chat/EnsureActiveLearningTest.php#L25) | HTTP 403 → 200 |
| 28 | `Http\Chat\EnsureActiveLearningTest` | `test_graduated_student_forbidden_on_show` | — | [35](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Chat/EnsureActiveLearningTest.php#L35) | HTTP 403 → 200 |
| 29 | `Http\CoachStudent\IndexTest` | `test_coach_sees_only_enrollments_in_assigned_certifications` | — | [57](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/CoachStudent/IndexTest.php#L57) | Other Cert：非表示 → 表示 |
| 30 | `Http\Dashboard\DashboardQueryCountTest` | `test_coach_dashboard_does_not_explode_with_more_enrollments` | — | [72](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Dashboard/DashboardQueryCountTest.php#L72) | SQL：16件以下 → 31件 |
| 31 | `Http\Enrollment\EnrollmentControllerTest` | `test_graduated_student_cannot_use_student_only_routes` | — | [153](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Enrollment/EnrollmentControllerTest.php#L153) | HTTP 403 → 302 |
| 32 | `Http\Enrollment\EnrollmentControllerTest` | `test_receive_certificate_returns_403_for_graduated_student` | — | [285](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Enrollment/EnrollmentControllerTest.php#L285) | HTTP 403 → 409 |
| 33 | `Http\Enrollment\UpdateExamDateTest` | `test_student_can_set_own_exam_date` | — | [35](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Enrollment/UpdateExamDateTest.php#L35) | 遷移先：受講登録詳細 → ダッシュボード |
| 34 | `Http\Invitation\ResendTest` | `test_admin_can_resend_invitation_with_force_true` | — | [53](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Invitation/ResendTest.php#L53) | 該当する招待メールのキュー登録：あり → なし |
| 35 | `Http\Invitation\StoreTest` | `test_admin_can_issue_invitation_for_coach_role_without_plan` | — | [59](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Invitation/StoreTest.php#L59) | 該当する招待メールのキュー登録：あり → なし |
| 36 | `Http\Invitation\StoreTest` | `test_dispatches_invitation_mail_and_inserts_status_log` | — | [219](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Invitation/StoreTest.php#L219) | 該当する招待メールのキュー登録：あり → なし |
| 37 | `Http\Learning\BrowseControllerTest` | `test_index_403_for_graduated_user` | — | [56](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Learning/BrowseControllerTest.php#L56) | HTTP 403 → 200 |
| 38 | `Http\Learning\BrowseControllerTest` | `test_show_part_forbidden_for_non_enrolled_student` | — | [97](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Learning/BrowseControllerTest.php#L97) | HTTP 403 → 200 |
| 39 | `Http\Learning\BrowseControllerTest` | `test_show_section_for_failed_enrollment_returns_403` | — | [159](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Learning/BrowseControllerTest.php#L159) | HTTP 403 → 200 |
| 40 | `Http\Learning\BrowseControllerTest` | `test_show_part_404_when_certification_archived` | — | [168](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Learning/BrowseControllerTest.php#L168) | HTTP 404 → 200 |
| 41 | `Http\Learning\BrowseControllerTest` | `test_show_chapter_404_when_certification_archived` | — | [178](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Learning/BrowseControllerTest.php#L178) | HTTP 404 → 200 |
| 42 | `Http\Learning\BrowseControllerTest` | `test_show_section_404_when_certification_archived` | — | [192](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Learning/BrowseControllerTest.php#L192) | HTTP 404 → 200 |
| 43 | `Http\Meeting\MeetingControllerTest` | `test_graduated_student_cannot_access_create` | — | [255](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Meeting/MeetingControllerTest.php#L255) | HTTP 403 → 200 |
| 44 | `Http\Meeting\MeetingControllerTest` | `test_store_blocks_double_booking_for_same_coach_and_slot` | — | [289](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Meeting/MeetingControllerTest.php#L289) | セッションの `error`：あり → なし |
| 45 | `Http\Meeting\MeetingControllerTest` | `test_cancel_refunds_meeting_quota` | — | [312](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Meeting/MeetingControllerTest.php#L312) | 1回分の返還履歴を期待 → テーブルは空 |
| 46 | `Http\MockExam\MockExamIndexQueryCountTest` | `test_index_query_count_does_not_grow_with_mock_exam_count` | — | [40](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/MockExam/MockExamIndexQueryCountTest.php#L40) | SQL：11件以下 → 28件 |
| 47 | `Http\MockExamCatalog\IndexShowTest` | `test_graduated_user_is_blocked_by_ensure_active_learning` | — | [70](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/MockExamCatalog/IndexShowTest.php#L70) | HTTP 403 → 200 |
| 48 | `Http\MockExamSession\LifecycleTest` | `test_submit_grades_session_and_updates_term` | — | [174](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/MockExamSession/LifecycleTest.php#L174) | 75.0 → 0.75 |
| 49 | `Http\MockExamSession\LifecycleTest` | `test_destroy_cancels_not_started_session` | — | [208](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/MockExamSession/LifecycleTest.php#L208) | BasicLearning → MockPractice |
| 50 | `Http\Part\IndexTest` | `test_assigned_coach_can_view_parts` | — | [40](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Part/IndexTest.php#L40) | HTTP 200 → 403 |
| 51 | `Http\Part\IndexTest` | `test_parts_are_listed_in_order_ascending` | — | [78](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Part/IndexTest.php#L78) | order：1, 2, 3 → 3, 1, 2 |
| 52 | `Http\Part\ShowTest` | `test_chapters_are_listed_in_order_ascending` | — | [38](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Part/ShowTest.php#L38) | order：1, 2, 3 → 3, 1, 2 |
| 53 | `Http\SectionQuiz\ShowTest` | `test_graduated_blocked_by_middleware` | — | [70](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/SectionQuiz/ShowTest.php#L70) | HTTP 403 → 200 |
| 54 | `Http\Settings\UpdateDefaultEnrollmentTest` | `test_graduated_student_is_forbidden_by_active_learning_middleware` | — | [120](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/Settings/UpdateDefaultEnrollmentTest.php#L120) | HTTP 403 → 302 |
| 55 | `Http\User\IndexTest` | `test_status_filter_excludes_withdrawn_by_default` | — | [101](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Http/User/IndexTest.php#L101) | 退会者のメールアドレス：非表示 → 表示 |
| 56 | `Middleware\EnsureActiveLearningTest` | `test_graduated_user_is_forbidden` | — | [68](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Middleware/EnsureActiveLearningTest.php#L68) | HTTP 403 → 200 |
| 57 | `Middleware\EnsureActiveLearningTest` | `test_withdrawn_user_is_forbidden` | — | [77](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Middleware/EnsureActiveLearningTest.php#L77) | HTTP 403 → 200 |
| 58 | `Middleware\EnsureActiveLearningTest` | `test_invited_user_is_forbidden` | — | [86](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/Middleware/EnsureActiveLearningTest.php#L86) | HTTP 403 → 200 |
| 59 | `UseCases\Auth\IssueInvitationActionTest` | `test_dispatches_invitation_mail` | — | [228](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/UseCases/Auth/IssueInvitationActionTest.php#L228) | 該当する招待メールのキュー登録：あり → なし |
| 60 | `UseCases\Auth\OnboardActionTest` | `test_transitions_user_to_in_progress_and_persists_profile` | — | [75](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/UseCases/Auth/OnboardActionTest.php#L75) | InProgress → Invited |
| 61 | `UseCases\Auth\OnboardActionTest` | `test_marks_invitation_accepted` | — | [93](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/UseCases/Auth/OnboardActionTest.php#L93) | Accepted → Pending |
| 62 | `UseCases\Dashboard\AdminDashboardCacheTest` | `test_admin_kpi_is_served_from_cache_on_second_fetch` | — | [48](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/UseCases/Dashboard/AdminDashboardCacheTest.php#L48) | 再取得時の集計値：2 → 5 |
| 63 | `UseCases\Dashboard\AdminDashboardCacheTest` | `test_completion_rate_is_served_from_cache_on_second_fetch` | — | [87](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/UseCases/Dashboard/AdminDashboardCacheTest.php#L87) | 再取得時の修了率：0.0 → 0.3333 |
| 64 | `UseCases\MockExamSession\GradeActionTest` | `test_grades_session_with_mixed_correct_and_wrong_answers` | — | [58](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/UseCases/MockExamSession/GradeActionTest.php#L58) | 60.0 → 0.6 |
| 65 | `UseCases\MockExamSession\GradeActionTest` | `test_grades_session_below_passing_score_as_fail` | — | [99](https://github.com/Mussy649/certify-lms/blob/c2d52e7f3781ca5462bdd4ff44c4a30afc02097c/tests/Feature/UseCases/MockExamSession/GradeActionTest.php#L99) | 50.0 → 0.5 |

## 6. 今後の回帰テストとの比較方法

完全修飾クラス名、メソッド名、データセット名（無名なら番号）の組み合わせでケースを照合する。行番号は参照用に限る。

1. 初期コミットと比較対象のテスト定義を照合し、新規追加・削除・名称変更を区別する。同じメソッドでもデータセットごとに比較する。
2. 実行範囲と結果を確認し、未実行とスキップを分ける。失敗一覧から消えたケースは、実行して成功した記録がある場合に限り成功とする。
3. 初回から失敗が続くケース、修正後に成功したケース、初回成功から新たに失敗したケースを集計する。継続失敗は失敗内容の変化も確認し、新規テストの結果は別に集計する。

## 7. 関連資料

[初期調査記録](initial-assessment.md)に環境構築とテスト用DBの接続確認の経緯を記載している。
