<?php

namespace App\Http\Controllers;

use App\Models\Angizesh;
use App\Models\Answer;
use App\Models\Course;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\ScoreQuestion;
use App\Models\Session;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Hekmatinasser\Verta\Verta;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class ExamController extends Controller
{
    /**
     * نمایش فرم ایجاد سوال (دانشجو)
     */
    public function studentCreate($session_id)
    {
        $session = Session::with('course')->findOrFail($session_id);
        $course = $session->course;

        $setting = Setting::where('course_id', $course->id)->first();

        if ($setting && !Auth::user()->hasRole('admin|teacher') && $setting->soal_last == 1) {
            $lastSession = Session::where('course_id', $course->id)
                ->orderBy('id', 'desc') // یا orderBy('session_number', 'desc') اگر چنین فیلدی دارید
                ->first();

            if (!$lastSession || $session->id != $lastSession->id) {
                return redirect()->back()->with('error', 'شما فقط می‌توانید برای آخرین جلسه این درس سوال طراحی کنید.');
            }
        }

        $settingDescription = $setting->tarahi_soal_desc ?? 'یک سؤال خلاقانه طراحی کنید که به یادگیری دوستانتان کمک کند و به نام خودتان منتشر شود. قبل از ارسال، حتماً سؤالاتی که دیگران طرح کرده اند را مرور کنید تا از تکراری نبودن سوال خود مطمئن شوید.';
        $settingScore = $setting->tarahi_soal_nomre ?? 10;

        return view('student.create-question', compact('session', 'course', 'settingDescription', 'settingScore'));
    }

    /**
     * ذخیره سوال جدید (دانشجو)
     */
    public function studentStore(Request $request, $session_id)
    {
        $type = (int) $request->type;

        $rules = [
            'question' => 'required|string|min:5',
            'type' => 'required|in:0,1',
        ];

        if ($type === 0) {
            $rules['options'] = 'required|array|size:4';
            $rules['options.*'] = 'required|string|min:1';
            $rules['correct_answer'] = 'required|integer|min:0|max:3';
        } else {
            $rules['options'] = 'required|array|min:1';
            $rules['options.0'] = 'required|string|min:1';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        if ($type === 1) {
            $shortAnswer = trim($request->options[0]);

            $wordCount = count(preg_split('/\s+/u', $shortAnswer, -1, PREG_SPLIT_NO_EMPTY));

            if ($wordCount > 3) {
                return redirect()->back()
                    ->with('error', 'پاسخ کوتاه باید حداکثر سه کلمه باشد.')
                    ->withInput();
            }
        }

        $session = Session::findOrFail($session_id);
        $setting = Setting::where('course_id', $session->course_id)->first();

        if ($setting && $setting->soal_last == 1) {
            $lastSession = Session::where('course_id', $session->course_id)
                ->orderBy('id', 'desc')
                ->first();

            if (!$lastSession || $session->id != $lastSession->id) {
                return redirect()->back()
                    ->with('error', 'شما فقط می‌توانید برای آخرین جلسه این درس سوال طراحی کنید.')
                    ->withInput();
            }
        }

        try {
            $user = Auth::user();

            if ($setting && $setting->max_soal && !$user->hasRole('teacher')) {
                $questionCount = Question::where('session_id', $session_id)
                    ->where('user_id', $user->id)
                    ->count();

                if ($questionCount >= $setting->max_soal) {
                    return redirect()->back()
                        ->with('error', 'شما به حداکثر تعداد مجاز سوال برای این جلسه رسیده‌اید.')
                        ->withInput();
                }
            }

            $isTeacher = $user->hasRole('teacher||admin');
            $status = $isTeacher ? 5 : null;

            $question = new Question;

            $question->question = $request->question;
            $question->type = $type;
            $question->user_id = $user->id;
            $question->session_id = $session_id;
            $question->status = $status;
            $question->star = 0;
            $question->counter = 0;
            $question->is_edit = 0;
            $question->score = 0;
            $question->comment = null;
            $question->level = '1';

            if ($type === 0) {
                $question->answer1 = trim($request->options[0]);
                $question->answer2 = trim($request->options[1]);
                $question->answer3 = trim($request->options[2]);
                $question->answer4 = trim($request->options[3]);
                $question->answer = (int) $request->correct_answer + 1;
            } else {
                $question->answer1 = null;
                $question->answer2 = null;
                $question->answer3 = null;
                $question->answer4 = null;
                $question->answer = trim($request->options[0]);
            }

            $question->save();

            $message = $isTeacher
                ? 'سوال شما با موفقیت ثبت و تایید شد.'
                : 'سوال شما با موفقیت ثبت شد و در انتظار تایید است.';

            return redirect()->back()->with('success', $message);
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'خطا در ثبت سوال: ' . $e->getMessage())
                ->withInput();
        }
    }

    public function studentUpdate(Request $request, $id)
    {
        $type = (int) $request->type;

        $rules = [
            'question' => 'required|string|min:5',
            'type' => 'required|in:0,1',
        ];

        if ($type === 0) {
            $rules['options'] = 'required|array|size:4';
            $rules['options.*'] = 'required|string|min:1';
            $rules['correct_answer'] = 'required|integer|min:0|max:3';
        } else {
            $rules['options'] = 'required|array|min:1';
            $rules['options.0'] = 'required|string|min:1';
        }

        $validator = Validator::make($request->all(), $rules);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        if ($type === 1) {
            $shortAnswer = trim($request->options[0]);
            $wordCount = count(preg_split('/\s+/u', $shortAnswer, -1, PREG_SPLIT_NO_EMPTY));

            if ($wordCount > 3) {
                return redirect()->back()
                    ->with('error', 'پاسخ کوتاه باید حداکثر سه کلمه باشد.')
                    ->withInput();
            }
        }

        try {
            $user = Auth::user();

            $question = Question::where('id', $id)
                ->where('user_id', $user->id)
                ->whereNull('status')
                ->firstOrFail();

            $session = Session::findOrFail($question->session_id);
            $setting = Setting::where('course_id', $session->course_id)->first();

            if ($setting && $setting->soal_last == 1) {
                $lastSession = Session::where('course_id', $session->course_id)
                    ->orderBy('id', 'desc')
                    ->first();

                if (!$lastSession || $session->id != $lastSession->id) {
                    return redirect()->back()
                        ->with('error', 'شما فقط می‌توانید سوالات آخرین جلسه این درس را ویرایش کنید.')
                        ->withInput();
                }
            }

            $question->question = $request->question;
            $question->type = $type;
            $question->is_edit = 1;

            if ($type === 0) {
                $question->answer1 = trim($request->options[0]);
                $question->answer2 = trim($request->options[1]);
                $question->answer3 = trim($request->options[2]);
                $question->answer4 = trim($request->options[3]);
                $question->answer = (int) $request->correct_answer + 1;
            } else {
                $question->answer1 = null;
                $question->answer2 = null;
                $question->answer3 = null;
                $question->answer4 = null;
                $question->answer = trim($request->options[0]);
            }

            $question->save();

            return redirect()->back()->with('success', 'سوال شما با موفقیت ویرایش شد.');
        } catch (ModelNotFoundException $e) {
            return redirect()->back()
                ->with('error', 'سوال موردنظر پیدا نشد یا امکان ویرایش آن وجود ندارد.')
                ->withInput();
        } catch (\Exception $e) {
            return redirect()->back()
                ->with('error', 'خطا در ویرایش سوال: ' . $e->getMessage())
                ->withInput();
        }
    }

    /**
     * نمایش یک سوال
     */
    public function show($id)
    {
        $question = Question::with(['user', 'session.course'])
            ->findOrFail($id);

        // دریافت نظرات (داوری‌ها)
        $scores = ScoreQuestion::where('question_id', $id)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get();

        // محاسبه میانگین نمرات
        $approvedScores = ScoreQuestion::where('question_id', $id)
            ->where('status', 'approved')
            ->pluck('score')
            ->toArray();

        $averageScore = count($approvedScores) > 0
            ? round(array_sum($approvedScores) / count($approvedScores), 2)
            : null;

        // وضعیت‌های مجاز برای تغییر
        $statusOptions = [
            null => 'در انتظار داوری',
            0 => 'برگشت خورده',
            1 => 'عالی',
            2 => 'خوب',
            3 => 'متوسط',
            4 => 'بد',
        ];

        // اطلاعات طراح
        $designer = $question->user;
        $designerName = $designer ? $designer->name . ' ' . $designer->family : 'نامشخص';

        return view('teacher.question-show', compact(
            'question',
            'scores',
            'averageScore',
            'statusOptions',
            'designerName'
        ))->with([
                    'pageTitle' => 'نمایش سوال',
                    'pageName' => 'سوال',
                    'pageDescription' => 'مشاهده جزئیات سوال',
                ]);
    }

    /**
     * به‌روزرسانی وضعیت سوال
     */
    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            'status' => 'nullable|in:0,1,2,3,4',
        ]);

        $question = Question::findOrFail($id);
        $question->status = $request->status;
        $question->save();

        $statusLabels = [
            null => 'در انتظار داوری',
            0 => 'برگشت خورده',
            1 => 'عالی',
            2 => 'خوب',
            3 => 'متوسط',
            4 => 'بد',
        ];

        return response()->json([
            'success' => true,
            'message' => 'وضعیت سوال با موفقیت تغییر یافت.',
            'status' => $request->status,
            'status_label' => $statusLabels[$request->status] ?? 'نامشخص',
        ]);
    }

    /**
     * حذف سوال
     */
    public function destroy($id)
    {
        $question = Question::findOrFail($id);

        // حذف داوری‌های مرتبط
        ScoreQuestion::where('question_id', $id)->delete();

        $question->delete();

        return redirect()->back()->with('success', 'سوال با موفقیت حذف شد.');
    }

    /**
     * لیست سوالات
     */
    public function list(Request $request)
    {
        $course = Course::findOrFail($request->course_id);
        $sessions = $course->sessions()->pluck('id');

        $questions = Question::whereIn('session_id', $sessions)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get();

        foreach ($questions as $question) {
            if ($question->user) {
                $question->designer_name = $question->user->hasRole('teacher')
                    ? 'استاد'
                    : $question->user->name . ' ' . $question->user->family;
            } else {
                $question->designer_name = 'نامشخص';
            }
            $question->level_text = match ($question->status) {
                1 => 'عالی',
                2 => 'خوب',
                3 => 'متوسط',
                4 => 'بد',
                5 => 'سوال استاد', // اضافه شد
                null => 'در انتظار تایید',
                default => 'نامشخص',
            };
        }

        return view('teacher.question-list', compact('questions', 'course'))->with([
            'pageTitle' => 'لیست سوالات',
            'pageName' => 'سوالات',
            'pageDescription' => 'لیست سوالات درس',
        ]);
    }

    /**
     * دریافت سوالات تصادفی (API)
     */
    public function getRandomQuestions($count = 10)
    {
        $questions = Question::with('user')
            ->where('status', '!=', 4)
            ->inRandomOrder()
            ->limit($count)
            ->get();

        $formattedQuestions = [];
        foreach ($questions as $q) {
            $options = [$q->answer1, $q->answer2, $q->answer3, $q->answer4];
            shuffle($options);
            $newCorrectIndex = array_search($q->answer, $options);

            $formattedQuestions[] = [
                'id' => $q->id,
                'question' => $q->question,
                'options' => $options,
                'correct_answer' => $newCorrectIndex,
                'level' => $q->status,
                'user_name' => $q->user->name ?? 'ناشناس',
            ];
        }

        return response()->json($formattedQuestions);
    }

    /**
     * دریافت سوالات برای آزمون
     */
    public function getQuestionsForExam($sessionId, $count = 20)
    {
        $questions = Question::where('session_id', $sessionId)
            ->where('status', '!=', 4)
            ->inRandomOrder()
            ->limit($count)
            ->get();

        $result = [];
        foreach ($questions as $q) {
            $options = [$q->answer1, $q->answer2, $q->answer3, $q->answer4];
            shuffle($options);
            $correctIndex = array_search($q->answer, $options);

            $result[] = [
                'id' => $q->id,
                'question' => $q->question,
                'options' => $options,
                'correct_answer' => $correctIndex,
                'level' => $q->status,
            ];
        }

        return $result;
    }

    /**
     * شروع خودآزمایی دانشجو (ویرایش شده برای تایمر)
     */
    public function startSelfTest($courseId)
    {
        $course = Course::findOrFail($courseId);
        $setting = Setting::where('course_id', $course->id)->first();

        if (!$setting) {
            return redirect()->back()->with('error', 'تنظیمات این دوره کامل نیست.');
        }

        $sessions = $course->sessions()->pluck('id');
        $totalQuestions = Question::whereIn('session_id', $sessions)
            ->whereIn('status', [1, 2])->count();

        if ($totalQuestions == 0) {
            return redirect()->back()->with('error', 'هیچ سوالی برای این درس وجود ندارد.');
        }

        $question = $this->getQuestionForSelfTest($sessions, $setting);

        if (!$question) {
            return redirect()->back()->with('error', 'هنوز سوالی برای خودآزمایی طرح نشده است.');
        }

        $user = Auth::user();

        $quiz = Quiz::create([
            'course_id' => $course->id,
            'user_id' => $user->id,
            'start' => Carbon::now(),
            'azmon_id' => null,
        ]);

        $q_num = $setting->q_num ?? 10;
        $num = 1;
        $showQuiz = $setting->show_quiz ?? 0;

        $shuffledOptions = [];

        if ((int) $question->type === 0) {
            $options = [
                ['label' => 'الف', 'value' => $question->answer1, 'index' => 0],
                ['label' => 'ب', 'value' => $question->answer2, 'index' => 1],
                ['label' => 'ج', 'value' => $question->answer3, 'index' => 2],
                ['label' => 'د', 'value' => $question->answer4, 'index' => 3],
            ];

            shuffle($options);
            $correctIndex = null;

            foreach ($options as $key => $opt) {
                if ($opt['index'] == ((int) $question->answer - 1)) {
                    $correctIndex = $key;
                    break;
                }
            }

            \Session::put('shuffled_question_' . $question->id, [
                'options' => $options,
                'correct_index' => $correctIndex,
            ]);

            $shuffledOptions = $options;
        }

        $answer = Answer::create([
            'quiz_id' => $quiz->id,
            'question_id' => $question->id,
            'answer' => null,
        ]);

        $timerData = [
            'enabled' => false,
            'type' => null,
            'time_per_question' => null,
            'total_time' => null,
        ];

        if ($setting->time_limit_khod == 1) {
            if ($setting->time_per_question > 0) {
                $timerData['enabled'] = true;
                $timerData['type'] = 'per_question';
                $timerData['time_per_question'] = $setting->time_per_question;
            } elseif ($setting->total_time_limit > 0) {
                $timerData['enabled'] = true;
                $timerData['type'] = 'total';
                $timerData['total_time'] = $setting->total_time_limit * 60;
            }
        }

        return view('student.self-test', compact(
            'question',
            'answer',
            'q_num',
            'num',
            'course',
            'showQuiz',
            'shuffledOptions',
            'timerData',
            'quiz'
        ))->with([
                    'pageTitle' => 'خودآزمایی',
                    'pageName' => 'خودآزمایی',
                    'pageDescription' => 'به سوالات با دقت پاسخ دهید',
                ]);
    }

    /**
     * دریافت سوال بعدی (ویرایش شده برای پذیرش پاسخ null و تایمر)
     */
    public function nextQuestion(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'answer_id' => 'required|exists:answers,id',
            'answer' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $currentAnswer = Answer::findOrFail($request->answer_id);
        $quiz = Quiz::findOrFail($currentAnswer->quiz_id);
        $course = Course::findOrFail($quiz->course_id);
        $setting = Setting::where('course_id', $course->id)->first();

        if (!$setting) {
            return response()->json([
                'success' => false,
                'message' => 'تنظیمات این دوره کامل نیست.',
            ]);
        }

        $q_num = $setting->q_num ?? 10;
        $showQuiz = $setting->show_quiz ?? 0;

        $currentQuestion = Question::findOrFail($currentAnswer->question_id);
        $hasAnswer = $request->filled('answer');

        $previousQuestion = null;
        $previousData = null;

        if ($hasAnswer) {
            if ((int) $currentQuestion->type === 0) {
                $selectedIndex = (int) $request->answer;
                $shuffledData = \Session::get('shuffled_question_' . $currentQuestion->id);
                $options = $shuffledData['options'] ?? [];

                if (!isset($options[$selectedIndex])) {
                    return response()->json([
                        'success' => false,
                        'message' => 'گزینه انتخاب‌شده معتبر نیست.',
                    ], 422);
                }

                // ذخیره شماره گزینه اصلی، نه شماره گزینه شافل‌شده
                $currentAnswer->answer = $options[$selectedIndex]['index'] + 1;
            } else {
                $currentAnswer->answer = trim($request->answer);
            }
        } else {
            $currentAnswer->answer = null;
        }

        $currentAnswer->save();

        if ($showQuiz == 1) {
            $previousQuestion = $currentQuestion;
            $isCorrect = false;

            if ((int) $currentQuestion->type === 0) {
                $shuffledData = \Session::get('shuffled_question_' . $currentQuestion->id);

                $options = $shuffledData['options'] ?? [
                    ['label' => 'الف', 'value' => $currentQuestion->answer1, 'index' => 0],
                    ['label' => 'ب', 'value' => $currentQuestion->answer2, 'index' => 1],
                    ['label' => 'ج', 'value' => $currentQuestion->answer3, 'index' => 2],
                    ['label' => 'د', 'value' => $currentQuestion->answer4, 'index' => 3],
                ];

                $correctIndex = null;
                $userAnswerIndex = null;

                foreach ($options as $index => $option) {
                    if ($option['index'] == ((int) $currentQuestion->answer - 1)) {
                        $correctIndex = $index;
                    }

                    if (
                        $currentAnswer->answer !== null &&
                        $option['index'] == ((int) $currentAnswer->answer - 1)
                    ) {
                        $userAnswerIndex = $index;
                    }
                }

                $isCorrect = $currentAnswer->answer !== null &&
                    (int) $currentAnswer->answer === (int) $currentQuestion->answer;

                $previousData = [
                    'type' => 0,
                    'question' => $currentQuestion->question,
                    'options' => $options,
                    'correct_index' => $correctIndex,
                    'user_answer_index' => $userAnswerIndex,
                    'is_correct' => $isCorrect,
                    'has_answer' => $hasAnswer,
                ];
            } else {
                $isCorrect = $currentAnswer->answer !== null &&
                    $this->normalizeShortAnswer($currentAnswer->answer) ===
                    $this->normalizeShortAnswer($currentQuestion->answer);

                $previousData = [
                    'type' => 1,
                    'question' => $currentQuestion->question,
                    'user_answer' => $currentAnswer->answer,
                    'correct_answer' => $currentQuestion->answer,
                    'is_correct' => $isCorrect,
                    'has_answer' => $hasAnswer,
                ];
            }
        }

        $oldQuestions = Answer::where('quiz_id', $quiz->id)
            ->pluck('question_id')->toArray();

        $totalAnswered = Answer::where('quiz_id', $quiz->id)->count();

        if ($totalAnswered >= $q_num) {
            return response()->json([
                'success' => true,
                'finished' => true,
                'quiz_id' => $quiz->id,
            ]);
        }

        $sessions = $course->sessions()->pluck('id');
        $nextQuestion = $this->getNextQuestionForSelfTest(
            $sessions,
            $setting,
            $oldQuestions
        );

        if (!$nextQuestion) {
            return response()->json([
                'success' => true,
                'finished' => true,
                'quiz_id' => $quiz->id,
            ]);
        }

        $shuffledOptions = [];

        if ((int) $nextQuestion->type === 0) {
            $options = [
                ['label' => 'الف', 'value' => $nextQuestion->answer1, 'index' => 0],
                ['label' => 'ب', 'value' => $nextQuestion->answer2, 'index' => 1],
                ['label' => 'ج', 'value' => $nextQuestion->answer3, 'index' => 2],
                ['label' => 'د', 'value' => $nextQuestion->answer4, 'index' => 3],
            ];

            shuffle($options);

            $correctIndex = null;

            foreach ($options as $key => $opt) {
                if ($opt['index'] == ((int) $nextQuestion->answer - 1)) {
                    $correctIndex = $key;
                    break;
                }
            }

            \Session::put('shuffled_question_' . $nextQuestion->id, [
                'options' => $options,
                'correct_index' => $correctIndex,
            ]);

            $shuffledOptions = $options;
        }

        $newAnswer = Answer::create([
            'quiz_id' => $quiz->id,
            'question_id' => $nextQuestion->id,
            'answer' => null,
        ]);

        $num = Answer::where('quiz_id', $quiz->id)->count();

        return response()->json([
            'success' => true,
            'finished' => false,
            'show_quiz' => $showQuiz,
            'previous' => $previousData,
            'next' => [
                'question_id' => $nextQuestion->id,
                'question_text' => $nextQuestion->question,
                'question_type' => (int) $nextQuestion->type,
                'options' => $shuffledOptions,
                'answer_id' => $newAnswer->id,
                'num' => $num,
                'total' => $q_num,
            ],
        ]);
    }

    /**
     * پایان خودآزمایی و نمایش نتیجه (غیر AJAX)
     */
    private function finishSelfTest($quiz, $course, $setting)
    {
        $answers = Answer::where('quiz_id', $quiz->id)->get();
        $totalQuestions = $answers->count();
        $correctAnswers = 0;

        foreach ($answers as $ans) {
            if ($ans->answer === null || $ans->answer === '') {
                continue;
            }

            $question = Question::find($ans->question_id);

            if (!$question) {
                continue;
            }

            if ((int) $question->type === 0) {
                if ((int) $ans->answer === (int) $question->answer) {
                    $correctAnswers++;
                }
            } else {
                if (
                    $this->normalizeShortAnswer($ans->answer) ===
                    $this->normalizeShortAnswer($question->answer)
                ) {
                    $correctAnswers++;
                }
            }
        }

        $score = $totalQuestions > 0
            ? ($correctAnswers * 20) / $totalQuestions
            : 0;

        $quiz->score = $score;
        $quiz->save();

        if ($setting->natije == '1') {
            return redirect()->route('student.selfTest.results', [
                'quiz_id' => $quiz->id,
            ])->with(
                    'success',
                    "از {$totalQuestions} سوال، به {$correctAnswers} سوال پاسخ صحیح دادید."
                );
        }

        return redirect()->route('view.coure.St', $course->id);
    }
    /**
     * نمایش نتایج (ویرایش شده برای پاسخ‌های null)
     */
    public function selfTestResults($quizId)
    {
        $quiz = Quiz::findOrFail($quizId);

        $answers = Answer::where('quiz_id', $quizId)->get()->keyBy('question_id');

        $questions = Question::whereIn('id', $answers->keys())->get();

        $totalQuestions = $questions->count();
        $correctAnswers = 0;

        foreach ($questions as $question) {
            $answer = $answers->get($question->id);

            $question->user_answer = $answer;
            $question->is_correct = false;
            $question->user_answer_index = null;
            $question->shuffled_options = [];

            if ((int) $question->type === 0) {
                $shuffledData = \Session::get('shuffled_question_' . $question->id);

                $options = $shuffledData['options'] ?? [
                    ['label' => 'الف', 'value' => $question->answer1, 'index' => 0],
                    ['label' => 'ب', 'value' => $question->answer2, 'index' => 1],
                    ['label' => 'ج', 'value' => $question->answer3, 'index' => 2],
                    ['label' => 'د', 'value' => $question->answer4, 'index' => 3],
                ];

                $question->shuffled_options = $options;
                $question->shuffled_correct_index = null;

                foreach ($options as $index => $option) {
                    if ($option['index'] == ((int) $question->answer - 1)) {
                        $question->shuffled_correct_index = $index;
                    }

                    if (
                        $answer && $answer->answer !== null &&
                        $option['index'] == ((int) $answer->answer - 1)
                    ) {
                        $question->user_answer_index = $index;
                    }
                }

                $question->is_correct = $answer &&
                    $answer->answer !== null &&
                    (int) $answer->answer === (int) $question->answer;
            } else {
                $question->user_answer_text = $answer->answer ?? null;
                $question->correct_answer_text = $question->answer;

                $question->is_correct = $answer &&
                    $answer->answer !== null &&
                    $this->normalizeShortAnswer($answer->answer) ===
                    $this->normalizeShortAnswer($question->answer);
            }

            if ($question->is_correct) {
                $correctAnswers++;
            }
        }

        $score = $totalQuestions > 0
            ? ($correctAnswers * 20) / $totalQuestions
            : 0;

        $motivational = $this->getMotivationalMessage($score);

        $course = Course::findOrFail($quiz->course_id);

        if (!$course->settings || $course->settings->natije != 1) {
            return redirect()->route('view.coure.St', $course->id);
        }

        $user = User::find($quiz->user_id);

        $quiz->score = $score;
        $quiz->save();

        return view('student.self-test-result', compact(
            'questions',
            'course',
            'user',
            'quiz',
            'score',
            'correctAnswers',
            'totalQuestions',
            'motivational'
        ));
    }

    // ==========================================
    // متدهای کمکی (Helper Methods)
    // ==========================================

    /**
     * دریافت سوال برای خودآزمایی از همان درس (رندم)
     */
    private function getQuestionForSelfTest($sessions, $setting)
    {
        $statusFilter = match ($setting->sath_khod ?? 2) {
            1 => [1],
            2 => [1, 2],
            3 => [2],
            default => [1, 2],
        };

        return Question::whereIn('session_id', $sessions)
            ->whereIn('status', $statusFilter)
            ->inRandomOrder()
            ->first();
    }

    /**
     * دریافت سوال بعدی خودآزمایی از همان درس (به جز سوالات قبلی)
     */
    private function getNextQuestionForSelfTest($sessions, $setting, $oldQuestions)
    {
        $statusFilter = match ($setting->sath_khod ?? 2) {
            1 => [1],
            2 => [1, 2],
            3 => [2],
            default => [1, 2],
        };

        return Question::whereIn('session_id', $sessions)
            ->where('type', 0)
            ->whereIn('status', $statusFilter)
            ->whereNotIn('id', $oldQuestions)
            ->inRandomOrder()
            ->first();
    }

    private function getMotivationalMessage($score)
    {
        $level = match (true) {
            $score == 20 => 1,
            $score >= 18 => 2,
            $score >= 15 => 3,
            $score >= 12 => 4,
            $score >= 10 => 5,
            default => 6,
        };

        return Angizesh::where('level', $level)->inRandomOrder()->first();
    }

    /**
     * دریافت وضعیت خودآزمایی برای دانشجو
     */
    public function getSelfTestStatus($courseId)
    {
        $course = Course::findOrFail($courseId);
        $setting = Setting::where('course_id', $course->id)->first();

        if (!$setting) {
            return response()->json([
                'success' => false,
                'message' => 'تنظیمات این دوره کامل نیست.',
            ]);
        }

        $sessions = $course->sessions()->pluck('id');
        $questionCount = $this->getQuestionCountForSelfTest($sessions, $setting);

        return response()->json([
            'success' => true,
            'total_questions' => min($questionCount, $setting->q_num ?? 10),
            'show_quiz' => $setting->show_quiz ?? 0,
            'show_results' => $setting->natije ?? 0,
        ]);
    }

    private function getCorrectOptionIndex($question)
    {
        $options = [
            $question->answer1,
            $question->answer2,
            $question->answer3,
            $question->answer4,
        ];

        return array_search($question->answer, $options); // 0,1,2,3
    }

    /**
     * دریافت داده‌های سوال برای ویرایش (AJAX)
     */
    public function getQuestionData($id)
    {
        $question = Question::findOrFail($id);

        return response()->json([
            'success' => true,
            'data' => $question,
        ]);
    }

    /**
     * به‌روزرسانی وضعیت سوال (استاد)
     */
    public function updateStatusTe(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'question' => 'required|string|min:5',
            'answer1' => 'required|string',
            'answer2' => 'required|string',
            'answer3' => 'required|string',
            'answer4' => 'required|string',
            'correct_answer' => 'required|integer|min:1|max:4',
            'status' => 'nullable|integer|min:0|max:4',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'errors' => $validator->errors(),
            ], 422);
        }

        $question = Question::findOrFail($id);
        $question->question = $request->question;
        $question->answer1 = $request->answer1;
        $question->answer2 = $request->answer2;
        $question->answer3 = $request->answer3;
        $question->answer4 = $request->answer4;
        $question->answer = $request->correct_answer;
        $question->status = $request->status;
        $question->save();

        return response()->json([
            'success' => true,
            'message' => 'سوال با موفقیت بروزرسانی شد.',
            'data' => $question,
        ]);
    }

    /**
     * دریافت لیست سوالات یک جلسه برای نمایش در مودال (AJAX)
     */
    public function getSessionQuestions($sessionId)
    {
        try {
            $questions = Question::where('session_id', $sessionId)
                ->with('user')
                ->withCount('scoreQuestions')
                ->orderBy('created_at', 'desc')
                ->get();

            $result = [];

            foreach ($questions as $q) {
                $date = '';

                if ($q->created_at) {
                    $verta = Verta::instance($q->created_at);
                    $date = $verta->format('Y/m/d');
                }

                $result[] = [
                    'id' => $q->id,
                    'question' => $q->question,
                    'answer1' => $q->answer1,
                    'answer2' => $q->answer2,
                    'answer3' => $q->answer3,
                    'answer4' => $q->answer4,
                    'answer' => $q->answer,
                    'user_id' => $q->user_id,
                    'type' => $q->type,
                    'status' => $q->status,
                    'user_name' => $q->user ? $q->user->name . ' ' . $q->user->family : 'نامشخص',
                    'date' => $date,
                    'editable' => $q->score_questions_count > 0 ? 0 : 1,
                ];
            }

            return response()->json([
                'success' => true,
                'questions' => $result,
                'count' => count($result),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطا در دریافت سوالات: ' . $e->getMessage(),
            ], 500);
        }
    }
    private function normalizeShortAnswer($answer)
    {
        $answer = trim((string) $answer);
        $answer = str_replace(['ي', 'ك'], ['ی', 'ک'], $answer);
        $answer = preg_replace('/\s+/u', ' ', $answer);

        return mb_strtolower($answer, 'UTF-8');
    }
}
