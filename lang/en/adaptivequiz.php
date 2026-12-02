<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Strings for the English language.
 *
 * @package    mod_adaptivequiz
 * @copyright  2013 onwards Remote-Learner {@link http://www.remote-learner.ca/}
 * @copyright  2022 onwards Vitaly Potenko <potenkov@gmail.com>
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['abilityestimated'] = 'Estimated ability';
$string['abilityestimated_help'] = 'The estimated ability of a test-taker aligns with the question difficulty at which the test-taker has a 50% probability of answering the question correctly. To identify the performance level, match the ability value with the questions level range (see the range after the \'/\' symbol).';
$string['activityreports'] = 'Attempts report';
$string['adaptivequiz:addinstance'] = 'Add a new adaptive quiz';
$string['adaptivequiz:attempt'] = 'Attempt adaptive quiz';
$string['adaptivequiz:manage'] = 'Manage item bank settings for adaptive quizzes';
$string['adaptivequiz:reviewattempts'] = 'Review adaptive quiz submissions';
$string['adaptivequiz:trustedfeedback'] = 'Write attempt feedback with scripts and markup that is shown without cleaning';
$string['adaptivequiz:viewreport'] = 'View adaptive quiz reports';
$string['adaptivequizname'] = 'Name';
$string['adaptivequizname_help'] = 'Enter the name of the Adaptive Quiz instance';
$string['all_attempts_deleted'] = 'All Adaptive Quiz attempts were deleted';
$string['all_grades_removed'] = 'All Adaptive Quiz grades were removed';
$string['answer'] = 'Answer';
$string['answers_display_name'] = 'Answers';
$string['attempt_questiondetails'] = 'Question Details';
$string['attempt_state'] = 'Attempt state';
$string['attempt_summary'] = 'Attempt Summary';
$string['attempt_user'] = 'User';
$string['attemptbusy'] = 'This attempt is being worked on right now. Please try again in a moment.';
$string['attemptclosed'] = 'The attempt has been manually closed.';
$string['attemptclosedstatus'] = 'Manually closed by {$a->current_user_name} (user-id: {$a->current_user_id}) on {$a->now}.';
$string['attemptcreatelocktimeout'] = 'Your attempt is just being started in another window or tab. Please wait a moment and try again.';
$string['attemptdebuginfocaption'] = 'Attempt debugging info';
$string['attemptdeleted'] = 'Attempt deleted for {$a->name} submitted on {$a->timecompleted}';
$string['attemptexpiredended'] = 'The time for your previous attempt had run out, so it was ended. You can start a new attempt.';
$string['attemptfeedback'] = 'Attempt feedback';
$string['attemptfeedback_help'] = 'The attempt feedback is displayed to the user once the attempt is finished.';
$string['attemptfeedbackdefaulttext'] = 'You\'ve finished the attempt, thank you for taking the quiz!';
$string['attemptfeedbackenable'] = 'Enable custom attempt feedback';
$string['attemptfeedbackforceclean'] = 'This site cleans all content ("Content cleaning everywhere"): scripts and unsafe markup in the feedback are removed when it is shown.';
$string['attemptfeedbackhdr'] = 'Attempt feedback';
$string['attemptfeedbackplaceholdersdesc'] = 'Available placeholders';
$string['attemptfeedbackplaceholdersdesc_help'] = 'Placeholders allow you to add a dynamic content, e.g. {{abilitymeasure}} placeholder will be replaced with the ability measure value in the feedback text displayed to user.';
$string['attemptfeedbackuntrusted'] = 'Scripts and unsafe markup are removed from the feedback when you save it. Only authors with the capability "Write attempt feedback with scripts and markup that is shown without cleaning" (mod/adaptivequiz:trustedfeedback) can add them.';
$string['attemptfinishedtimestamp'] = 'Attempt finish time';
$string['attemptfirst'] = 'First attempt';
$string['attemptlast'] = 'Last attempt';
$string['attemptlost'] = 'This attempt does not exist any more - it was reset or deleted. Please start the activity again.';
$string['attemptnofirstquestion'] = 'Sorry, but couldn\'t define the first question to start the attempt, the quiz is possibly misconfigured. ';
$string['attemptquestion_ability'] = 'Ability Measure';
$string['attemptquestion_abilitylogits'] = 'Measured Ability (logits)';
$string['attemptquestion_difficulty'] = 'Question Difficulty (logits)';
$string['attemptquestion_diffsum'] = 'Difficulty Sum';
$string['attemptquestion_level'] = 'Question Level';
$string['attemptquestion_rightwrong'] = 'Answer Correct/Wrong';
$string['attemptquestion_stderr'] = 'Standard Error (&plusmn;&nbsp;logits)';
$string['attemptquestionsprogress'] = 'Questions progress: {$a}';
$string['attemptquestionsprogress_help'] = 'The maximum number of questions displayed here is not necessarily the number of questions you have to take during the quiz. It is the MAXIMUM POSSIBLE number of questions you might take, the quiz may finish earlier if the ability measure is sufficiently defined.';
$string['attemptsallowed'] = 'Attempts allowed';
$string['attemptsallowed_help'] = 'The number of times a student may attempt this activity';
$string['attemptsnumber'] = 'Attempts: {$a}';
$string['attemptsnumberlinktitle'] = 'View attempts report';
$string['attemptstarttime'] = 'Attempt start time';
$string['attemptstate'] = 'State of attempt';
$string['attemptstopcriteria'] = 'Reason for stopping attempt';
$string['attemptsusernoprevious'] = 'You haven\'t attempted this quiz yet.';
$string['attemptsuserprevious'] = 'Your previous attempts';
$string['attempttotaltime'] = 'Total time (hh:mm:ss)';
$string['back_to_all_questions'] = '&laquo; Back to all questions';
$string['bestscore'] = 'Best Score';
$string['bestscorestderror'] = 'Standard Error';
$string['browsersecurity'] = 'Browser security';
$string['browsersecurity_help'] = 'If "Full screen pop-up with some JavaScript security" is selected the quiz will only start if the student has a JavaScript-enabled web-browser, the quiz appears in a full screen popup window that covers all the other windows and has no navigation controls and students are prevented, as far as is possible, from using facilities like copy and paste';
$string['calcerrorwithinlimits'] = 'Calculated standard error of {$a->calerror} is within the limits imposed by the activity {$a->definederror}';
$string['catmodelsessionerror'] = '{$a}';
$string['closeattempt'] = 'Close attempt';
$string['completionattemptcompletedcminfo'] = 'Complete an attempt';
$string['completionattemptcompletedform'] = 'Student must have al least one completed attempt on this activity';
$string['completionvalidresultcminfo'] = 'Achieve a valid result';
$string['completionvalidresultform'] = 'Student must have at least one completed attempt with a valid result';
$string['confirmcloseattempt'] = 'Are you sure that you wish to close and finalize this attempt of {$a->name}?';
$string['confirmcloseattemptscore'] = '{$a->num_questions} questions were answered and the score so far is {$a->measure} {$a->standarderror}.';
$string['confirmcloseattemptstats'] = 'This attempt was started on {$a->started} and last updated on {$a->modified}.';
$string['confirmdeleteattempt'] = 'Confirming the deletion of attempt from {$a->name} submitted on {$a->timecompleted}';
$string['debuginfoenable'] = 'Display debugging info during attempts';
$string['debuginfoenable_help'] = 'This is intended for developers only and will not add any valuable output for students.';
$string['deleteattemp'] = 'Delete attempt';
$string['discrimination_display_name'] = 'Discrimination';
$string['downloadcsv'] = 'Download CSV';
$string['enterrequiredpassword'] = 'Enter required password';
$string['errorattemptstate'] = 'There was an error in determining the state of the attempt';
$string['errorclosingattempt_alreadycomplete'] = 'This attempt is already complete, it cannot be manually closed.';
$string['errorfetchingquest'] = 'Unable to fetch a question for level {$a->level}';
$string['errorlastattpquest'] = 'Error checking the response value for the last attempted question';
$string['errornumattpzero'] = 'Error with number of questions attempted equals zero, but user submitted an answer to previous question';
$string['errorsumrightwrong'] = 'Sum of correct and incorrect answers does not equal the total number of questions attempted';
$string['eventattemptcompleted'] = 'Attempt completed';
$string['eventresultpageviewed'] = 'Result page viewed';
$string['formelementdecimal'] = 'Input a decimal number.  Maximum 10 digits long and maximum 5 digits to the right of the decimal point';
$string['formelementempty'] = 'Input a positive integer from 1 to 999';
$string['formelementnegative'] = 'Input a positive number from 1 to 999';
$string['formelementnumeric'] = 'Input a numeric value from 1 to 999';
$string['formlowlevelgreaterthan'] = 'Lowest level must be less than highest level';
$string['formminquestgreaterthan'] = 'Minimum number of questions must be less than maximum number of questions';
$string['formstartleveloutofbounds'] = 'The starting level must be a number that is inbetween the lowest and highest level';
$string['formstderror'] = 'Must enter a percent less than 50 and greater than or equal to 0';
$string['functiondisabledbysecuremode'] = 'That functionality is currently disabled';
$string['gradehighest'] = 'Highest grade';
$string['grademethod'] = 'Grading method';
$string['grademethod_help'] = 'When multiple attempts are allowed, the following methods are available for calculating the final quiz grade:

* Highest grade of all attempts
* First attempt (all other attempts are ignored)
* Last attempt (all other attempts are ignored)';
$string['gradingmode'] = 'Grading';
$string['gradingmode_help'] = 'Whether the activity puts a grade into the gradebook. Without grading the attempts are measured and judged as always - a valid result stays valid, feedback and the completion rule "valid result" work - but there is no grade, no pass mark and no grade for LTI. Completion by receiving or passing a grade is not possible then.';
$string['gradingmode_off'] = 'No grading';
$string['gradingmode_on'] = 'Graded';
$string['gradingmodeoffcompletion'] = 'Without grading there is no grade to receive or to pass. Use the completion rule "valid result" instead.';
$string['graphlegend_error'] = 'Standard Error';
$string['highestlevel'] = 'Highest level of difficulty';
$string['highestlevel_help'] = 'The highest or most difficult level the assessment can select questions from.  During an attempt the activity will not go beyond this level of difficulty';
$string['highlevelusers'] = 'Users above the question-level';
$string['id'] = 'ID';
$string['indvuserreport'] = 'Individual user attempts report for {$a}';
$string['itembankaddqbankbn'] = 'Add selected question banks';
$string['itembankassignedqbanks'] = 'Assigned question banks';
$string['itembankassignedqcats'] = 'Assigned single question categories';
$string['itembankassignqbank'] = 'Assign new question bank';
$string['itembankassignqcat'] = 'Assign new question category';
$string['itembankbtn'] = 'Item bank';
$string['itembankeditqbanks'] = 'Edit question banks assignment';
$string['itembankinvalidlevel'] = 'No questions of this level found in the item bank';
$string['itembankitemadminvalidparams'] = 'Some item administration parameters for this module are invalid';
$string['itembankitemadmnoparams'] = 'Item administration parameters are not set for this module yet.';
$string['itembankitemadmnoqbanks'] = 'Item administration settings are available only when there are question banks assigned to the item bank.';
$string['itembankitemadmparams'] = 'Item administration parameters';
$string['itembankitemadmparamsedit'] = 'Edit parameters';
$string['itembanknewassignflash'] = 'New question banks have been assigned to the item bank.';
$string['itembanknoqcats'] = 'No single question categories assigned yet.';
$string['itembanknotconfiguredinfomanager'] = 'Item bank is not configured properly for this adaptive quiz module at this moment.<br />Your students will not be able to attempt the module until the item bank configuration is completed.';
$string['itembanknotconfiguredinfostudent'] = 'Item bank is not configured properly for this adaptive quiz module at this moment.<br />This is either a brand new module added to the course or the course manager is currently updating the item bank configuration.';
$string['itembankothercoursesqbanks'] = 'Question banks from other courses';
$string['itembankothercoursesqcats'] = 'Question categories from question banks from other courses';
$string['itembankpagetitle'] = '{$a}: item bank';
$string['itembankqbankunassignconfirm'] = 'Are you sure you want to unassign the question bank \'{$a}\' from the current adaptive quiz module? Please note, the quetion bank itself will not be affected.';
$string['itembankqbankunassignsuccess'] = 'Question bank has been successfully unassigned.';
$string['itembankqcatunlinkconfirm'] = 'Are you sure you want to unassign the question category \'{$a}\' from the current adaptive quiz module? Please note, the quetion category itself will not be affected.';
$string['itembankselectqbank'] = 'Select question bank';
$string['itembankthiscourseqbanks'] = 'Question banks in this course';
$string['itembankthiscourseqcats'] = 'Question categories in question banks in this course';
$string['itembankunlinkitem'] = 'Unassign from the item bank';
$string['itembankunlinkqbank'] = 'Unassign from the item bank';
$string['itembankunlinksuccess'] = 'Successfully unassigned from the item bank.';
$string['keepgrades'] = 'Keep existing grades when grading settings change';
$string['keepgrades_help'] = 'When set, a change of grading, link function, pass score or steepness - and of the item battery a link function reads - does not compute the grades of finished attempts again; new attempts are graded with the current settings. An administrator can compute them again on purpose with cli/regrade_results.php --relink (preview first, then --confirm). Moodle keeps the pass mark per grade item, not per attempt: a new pass score can still change who passed and the completion by a passing grade, even though the grades stay.';
$string['leveloutofbounds'] = 'Requested level {$a->level} out of bounds for the attempt';
$string['linkfunction'] = 'Link function';
$string['linkfunction_default'] = 'Default of the result source';
$string['linkfunction_fisher_rao'] = 'Fisher-Rao arc length (information of the item battery)';
$string['linkfunction_guttman_pass'] = 'All or nothing at the pass score';
$string['linkfunction_help'] = 'How a result becomes a grade between 0 and 100 %. L and U are the bounds of the result range, P the pass score, k the steepness.<ul><li>Linear: evenly from L (0 %) to U (100 %).</li><li>Piecewise linear: L to P onto 0-50 %, P to U onto 50-100 %. Needs a pass score inside the range.</li><li>Logistic, middle: an S-curve with 50 % in the middle of the range; it does not reach 0 or 100 %.</li><li>Logistic, pass score: an S-curve with 50 % at the pass score.</li><li>All or nothing: 100 % from the pass score on, 0 % below.</li><li>Fisher-Rao: the share of the measurement precision of the item battery between L and the result - the scale counts most where the items measure best. It uses the item battery as it is calibrated now. If it cannot be computed, the attempt gets no grade.</li></ul>';
$string['linkfunction_linear'] = 'Linear';
$string['linkfunction_logistic_mid'] = 'Logistic, 50 % in the middle of the range';
$string['linkfunction_logistic_pass'] = 'Logistic, 50 % at the pass score';
$string['linkfunction_piecewise_pass50'] = 'Piecewise linear, pass score at 50 %';
$string['linkneedspassscore'] = 'This link function needs a pass score.';
$string['linknoinformation'] = 'The result source offers no usable test information for this activity, so the Fisher-Rao link function cannot compute grades.';
$string['linkpassinsiderange'] = 'For this link function the pass score must lie strictly inside the result range.';
$string['linksteepness'] = 'Steepness k';
$string['linksteepness_help'] = 'Steepness of the logistic link functions: the larger k, the steeper the S-curve around its middle. Empty means 1.';
$string['linksteepnessinvalid'] = 'The steepness must be a number above 0.';
$string['lowestlevel'] = 'Lowest level of difficulty';
$string['lowestlevel_help'] = 'The lowest or least difficult level the assessment can select questions from.  During an attempt the activity will not go beyond this level of difficulty';
$string['lowlevelusers'] = 'Users below the question-level';
$string['maximumquestions'] = 'Maximum number of questions';
$string['maximumquestions_help'] = 'The maximum number of questions the student can attempt';
$string['maxquestattempted'] = 'Maximum number of questions attempted';
$string['midlevelusers'] = 'Users near the question-level';
$string['minimumquestions'] = 'Minimum number of questions';
$string['minimumquestions_help'] = 'The minimum number of questions the student must attempt';
$string['missingtagprefix'] = 'Missing tag prefix';
$string['modformcatmodel'] = 'CAT model';
$string['modformcatmodel_help'] = 'Choose a CAT model subplugin to drive this activity. Leaving this empty uses the built-in adaptive algorithm. Changing the selection reloads the form, because the settings below depend on it.';
$string['modformcatmodelheader'] = 'CAT model';
$string['modformcatmodelnone'] = 'Built-in algorithm';
$string['modformshowattemptprogress'] = 'Show quiz progress to students';
$string['modformshowattemptprogress_help'] = 'When selected, during attempt, a student will see a progress bar depicting how many questions are answered out of the maximum number.';
$string['modformsubmitcatmodeloption'] = 'Apply CAT model selection';
$string['modulename'] = 'Adaptive Quiz';
$string['modulename_help'] = 'The Adaptive Quiz activity enables a teacher to create quizes that efficiently measure the takers\' abilities. Adaptive quizes are comprised  of questions selected from the question bank that are tagged with a score of their difficulty. The questions are chosen to match the estimated ability level of the  current test-taker. If the test-taker succeeds on a question, a more challenging question is presented next. If the test-taker answers a question incorrectly, a less-challenging question is presented next. This technique will develop into a sequence of questions converging on the test-taker\'s effective ability level. The quiz stops when the test-taker\'s ability is determined to the required accuracy.

This activity is best suited to determining an ability measure along a unidimensional scale. While the scale can be very broad, the questions must all provide a measure of ability or aptitude on the same scale. In a placement test for example, questions low on the scale that novices are able to answer correctly should also be answerable by experts, while questions higher on the scale should only be answerable by experts or a lucky guess. Questions that do not discriminate between takers of different abilities on will make the test ineffective and may provide inconclusive results.

Questions used in the Adaptive Quiz must

 * be automatically scored as correct/incorrect
 * be tagged with their difficulty using \'adpq_\' followed by a positive integer that is within the range for the quiz

The Adaptive Quiz can be configured to

 * define the range of question-difficulties/user-abilities to be measured. 1-10, 1-16, and 1-100 are examples of valid ranges.
 * define the precision required before the quiz is stopped. Often an error of 5% in the ability measure is an appropriate stopping rule
 * require a minimum number of questions to be answered
 * require a maximum number of questions that can be answered

This description and the testing process in this activity are based on <a href="http://www.rasch.org/memo69.pdf">Computer-Adaptive Testing: A Methodology Whose Time Has Come</a> by John Michael Linacre, Ph.D. MESA Psychometric Laboratory - University of Chicago. MESA Memorandum No. 69.';
$string['modulenameplural'] = 'Adaptive Quiz';
$string['na'] = 'n/a';
$string['name'] = 'Name';
$string['noattemptsallowed'] = 'No more attempts allowed at this activity';
$string['nonewmodules'] = 'No Adaptive Quiz instances found';
$string['nopermission'] = 'You don\t have permission to view this resource';
$string['noquestionbanks'] = 'No question banks assigned yet.';
$string['notinprogress'] = 'This attempt is not in progress.';
$string['notyourattempt'] = 'This is not your attempt at the activity';
$string['numofattemptshdr'] = 'Number of attempts';
$string['passpercentage'] = 'Grade to pass';
$string['passpercentageinvalid'] = 'The stored pass score does not fit the range of the result source; the gradebook has no grade to pass.';
$string['passpercentagenone'] = 'No pass score: the gradebook has no grade to pass.';
$string['passpercentagevalue'] = 'A pass score of {$a->score} is a grade to pass of {$a->percent} % in the gradebook.';
$string['passscore'] = 'Pass score';
$string['passscore_help'] = 'The score needed to pass, in the units of the result source and within its range (see "Result source"). The gradebook receives it as a percentage of the range, which becomes the grade to pass - for example, a pass score of 1 on a range from -4 to 4 is a grade to pass of 62.5 %. Leave empty for no grade to pass.';
$string['passscorenorange'] = 'A pass score needs a result source with a valid range (lower bound below upper bound). The range is currently {$a->lower} to {$a->upper}.';
$string['passscoreoutofrange'] = 'The pass score must lie within the range of the result source, from {$a->lower} to {$a->upper}.';
$string['percent_correct_display_name'] = '% Correct';
$string['placeholdercopied'] = 'Copied to clipboard';
$string['pluginadministration'] = 'Adaptive Quiz';
$string['pluginname'] = 'Adaptive Quiz';
$string['privacy:attemptpath'] = 'Attempt {$a}';
$string['privacy:metadata:adaptivequiz_attempt'] = 'Details of the attempts a user has made on an adaptive quiz, including the estimated ability.';
$string['privacy:metadata:adaptivequiz_attempt:attemptstate'] = 'Whether the attempt is in progress or completed.';
$string['privacy:metadata:adaptivequiz_attempt:attemptstopcriteria'] = 'The reason the attempt stopped.';
$string['privacy:metadata:adaptivequiz_attempt:difficultysum'] = 'The sum of the difficulty levels of the questions administered.';
$string['privacy:metadata:adaptivequiz_attempt:measure'] = 'The ability measured for the user in this attempt.';
$string['privacy:metadata:adaptivequiz_attempt:questionsattempted'] = 'The number of questions the user answered.';
$string['privacy:metadata:adaptivequiz_attempt:resultpercent'] = 'The result as a percentage of its range: the grade of the attempt.';
$string['privacy:metadata:adaptivequiz_attempt:resultreason'] = 'Why the result of the attempt is not valid, if it is not.';
$string['privacy:metadata:adaptivequiz_attempt:resultscore'] = 'The score of a valid result, in the units of the result source.';
$string['privacy:metadata:adaptivequiz_attempt:resultvalid'] = 'Whether the attempt produced a valid result.';
$string['privacy:metadata:adaptivequiz_attempt:standarderror'] = 'The standard error of the measured ability.';
$string['privacy:metadata:adaptivequiz_attempt:stopcode'] = 'Why the attempt ended, as a code.';
$string['privacy:metadata:adaptivequiz_attempt:stopnoticeack'] = 'When the user confirmed the notice about how the attempt ended.';
$string['privacy:metadata:adaptivequiz_attempt:timecreated'] = 'The time the attempt was started.';
$string['privacy:metadata:adaptivequiz_attempt:timemodified'] = 'The time the attempt was last changed.';
$string['privacy:metadata:adaptivequiz_attempt:uniqueid'] = 'The question usage that holds the answers given during the attempt.';
$string['privacy:metadata:adaptivequiz_attempt:userid'] = 'The user the attempt belongs to.';
$string['privacy:metadata:adaptivequizcatmodel'] = 'CAT model subplugins keep results of their own for an attempt, such as estimated abilities.';
$string['privacy:metadata:core_grades'] = 'The adaptive quiz stores the grade of an attempt in the gradebook.';
$string['privacy:metadata:core_question'] = 'The answers given during an attempt are stored by the question subsystem.';
$string['privacy:metadata:preference:answersdistributionchart'] = 'The chart settings a user chose for the answers distribution report.';
$string['privacy:metadata:preference:usersattemptsreport'] = 'The filter and paging settings a user chose for the users attempts report.';
$string['question_report'] = 'Question Analysis';
$string['questionanalysisbtn'] = 'Question Analysis';
$string['questionnumber'] = 'Question #';
$string['questions_report'] = 'Questions Report';
$string['questionsattempted'] = 'Sum of questions attempted';
$string['recentactquestionsattempted'] = 'Questions attempted: {$a}';
$string['recentattemptstate'] = 'State of attempt:';
$string['recentcomplete'] = 'Completed';
$string['recentinprogress'] = 'In progress';
$string['reportanswersdistributionchartdisplaystacked'] = 'Display bars stacked';
$string['reportanswersdistributionchartnumrightlabel'] = 'Number of correct answers';
$string['reportanswersdistributionchartnumwronglabel'] = 'Number of wrong answers';
$string['reportanswersdistributionchartxaxislabel'] = 'Question difficulty';
$string['reportanswersdistributionchartyaxislabel'] = 'Number of answers';
$string['reportattemptadmanswerright'] = 'C';
$string['reportattemptadmanswerwrong'] = 'W';
$string['reportattemptadmchartadmdifflabel'] = 'Administered Difficulty';
$string['reportattemptadmcharttargetdifflabel'] = 'Target Difficulty';
$string['reportattemptanswerdistributiontab'] = 'Answer Distribution';
$string['reportattemptgraphtab'] = 'Attempt Graph';
$string['reportattemptgraphtabletitle'] = 'Table View of Attempt Graph';
$string['reportattemptquestionsdetailstab'] = 'Questions Details';
$string['reportattemptreviewpageheading'] = '{$a->quizname} - reviewing attempt by {$a->fullname} submitted on {$a->finished}';
$string['reportattemptsbothenrolledandnotenrolled'] = 'all users who ever made attempts';
$string['reportattemptsdownloadfilename'] = '{$a}_attempts_report';
$string['reportattemptsenrolledwithattempts'] = 'participants who made attempts';
$string['reportattemptsenrolledwithnoattempts'] = 'participants without attempts made';
$string['reportattemptsfilterformheader'] = 'Filtering';
$string['reportattemptsfilterformsubmit'] = 'Filter';
$string['reportattemptsfilterincludeinactiveenrolments'] = 'Include users with inactive enrolments';
$string['reportattemptsfilterincludeinactiveenrolments_help'] = 'Whether include users with suspended enrolments.';
$string['reportattemptsfilterusers'] = 'Show';
$string['reportattemptsnotenrolled'] = 'not enrolled users who made attempts';
$string['reportattemptspersistentfilter'] = 'Persistent filter';
$string['reportattemptspersistentfilter_help'] = 'When checked, the filter settings below will be stored when submitted, and then applied each time you visit the report page.';
$string['reportattemptsprefsformheader'] = 'Report Preferences';
$string['reportattemptsprefsformsubmit'] = 'Apply';
$string['reportattemptsresetfilter'] = 'Reset filter';
$string['reportattemptsshowinitialbars'] = 'Show initials bar';
$string['reportattemptsummarytab'] = 'Attempt Summary';
$string['reportattemptsusersperpage'] = 'Number of users displayed:';
$string['reportindividualuserattemptpageheading'] = '{$a->quizname} - individual user attempts report for {$a->username}';
$string['reportpageunavailableforcustomcatmodel'] = 'This page is not available when a custom CAT model is in use.';
$string['reportquestionanalysispageheading'] = '{$a} - questions report';
$string['reportuserattemptstitleshort'] = '{$a}\'s attempts';
$string['requirepassword'] = 'Required password';
$string['requirepassword_help'] = 'Students are required to enter a password before beginning their attempt';
$string['requirepasswordmessage'] = 'To attempt this quiz you need to know the quiz password';
$string['resetadaptivequizsall'] = 'Delete all Adaptive Quiz attempts';
$string['resetattemptsbusy'] = 'Attempts kept because a request of their participant was running: {$a}. Run the reset again to remove them.';
$string['restartattemptbtn'] = 'Start a new attempt';
$string['restartattemptconfirm'] = 'Your attempt in progress will be ended and counted as it is. Start a new attempt?';
$string['restartnotallowed'] = 'No further attempt is allowed, so the attempt in progress can only be continued.';
$string['result'] = 'Result';
$string['resulterrorlinkfunction'] = 'The result source asks for the link function "{$a}", which this version of the adaptive quiz does not know. No grade can be computed.';
$string['resulterrorlinkfunctionduplicate'] = 'Two link functions use the identifier "{$a}". Identifiers must be unique; no grade can be computed until one of them is removed.';
$string['resultsource'] = 'Result source';
$string['resultsource_help'] = 'Where the results of this activity come from, and on which range they lie. Every valid result is graded as a percentage of this range: 100 * (score - lower) / (upper - lower), limited to 0 to 100. An attempt without a valid result gets no grade - not 0. The range of an attempt is kept as it was when the attempt was finished; later changes do not change the grades of earlier attempts.';
$string['resultsourcebuiltin'] = 'Built-in algorithm (ability measure on the difficulty levels)';
$string['resultsourcenone'] = 'CAT model without a result source';
$string['resultsourcenotgradable'] = '{$a}: the results are not passed to the gradebook.';
$string['resultsourcerange'] = '{$a->label}: range {$a->lower} to {$a->upper}';
$string['resumeattemptbtn'] = 'Continue attempt';
$string['resumeattemptinfo'] = 'You have an attempt in progress, started {$a}.';
$string['resumeattemptitemexpired'] = 'The time for the question you were on has run out. If you continue, you get a new question; the one that ran out counts as not solved.';
$string['resumenewquestionbtn'] = 'Continue with a new question';
$string['reviewactions'] = 'Leave the attempt review';
$string['reviewattempt'] = 'Review attempt';
$string['reviewattemptreport'] = 'Reviewing attempt by {$a->fullname} submitted on {$a->finished}';
$string['reviewbacktoattempts'] = 'Back to {$a}\'s attempts';
$string['reviewtocourse'] = 'Go to course';
$string['score'] = 'Score';
$string['showabilitymeasurefeedback'] = 'Show ability measure to students on the feedback page';
$string['showabilitymeasurefeedback_help'] = 'With this setting enabled, a student may see the ability estimation as a standard widget on the attempt finished page. Please note, this does not interfere with displaying the measure value inside the custom feedback text when configured using placeholders.';
$string['showabilitymeasuresummary'] = 'Show ability measure to students in their attempts overview';
$string['showabilitymeasuresummary_help'] = 'With this setting enabled, a student may see the ability estimation in their attempts overview.';
$string['standarderror'] = 'Standard Error to stop';
$string['standarderror_help'] = 'When the amount of error in the measure of the user\'s ability drops below this amount, the quiz will stop. Tune this value from the default of 5% to require more or less precision in the ability measure';
$string['standarderrorhdr'] = 'Standard error';
$string['startattemptbtn'] = 'Start attempt';
$string['startinglevel'] = 'Starting level of difficulty';
$string['startinglevel_help'] = 'The the student begins an attempt, the activity will randomly select a question matching the level of difficulty';
$string['statistic'] = 'Statistic';
$string['stopnotice_error'] = 'Your test could not be continued because of a technical problem. The answers you submitted are saved. Please contact the person responsible for the test.';
$string['stopnotice_manual'] = 'Your attempt was closed by a teacher. The answers you submitted are saved.';
$string['stopnotice_noeligiblebeforeminimum'] = 'There were not enough suitable questions for you to reach the minimum length of the test, so it was ended early. The answers you submitted are saved; whether they give a result is shown below.';
$string['stopnotice_noeligiblequestions'] = 'There are no further suitable questions for you at the moment, so the test was ended. The answers you submitted are saved.';
$string['stopnotice_restarted'] = 'You ended this attempt to start a new one. The answers you submitted are saved.';
$string['stopnotice_scalescomplete'] = 'Every part of the test has been measured as far as the test requires, so no further questions were needed.';
$string['stopnotice_targetprecision'] = 'Your answers were enough to determine your result with the required precision, so no further questions were needed.';
$string['stopnotice_timelimit'] = 'The time available for this test has run out, so the test was ended automatically. The answers you submitted before are saved; a question you had not submitted yet does not count.';
$string['stopnotice_timelimit_limit'] = 'The time limit was {$a}.';
$string['stopnotice_unknown'] = 'Your test was ended automatically. The answers you submitted are saved.';
$string['stopnoticetitle_error'] = 'Your test was ended by a technical problem';
$string['stopnoticetitle_info'] = 'Your test has ended';
$string['submitanswer'] = 'Submit answer';
$string['times_used_display_name'] = 'Times Used';
$string['updateattempterror'] = 'Error trying to update attempt record';
$string['user'] = 'User';
$string['value'] = 'Value';
$string['wrongpassword'] = 'Password is incorrect';
