<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// This program is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Brazilian Portuguese translation.
 *
 * @package   mcptool_quiz
 * @copyright 2026 Eduardo Kraus
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

$string['pluginname'] = 'Ferramentas MCP para Questionário';
$string['privacy:metadata'] = 'Esta integração não armazena dados pessoais próprios.';
$string['quiz_validate_description'] = 'Avalia um questionário com um perfil pedagógico versionado usando dados de auditoria somente para leitura. Nenhuma configuração ou tentativa é alterada.';
$string['quiz_validate_title'] = 'Validar questionário';
$string['quizbusy'] = 'O questionário está ocupado. Gere uma nova prévia e tente novamente.';
$string['quizcompletioninvalid'] = 'Modo ou regras de conclusão inválidos. A conclusão automática exige visualização ou nota, e a conclusão por nota exige nota positiva.';
$string['quizcompletionunavailable'] = 'O acompanhamento de conclusão não está habilitado neste curso.';
$string['quizduplicatename'] = 'Já existe um questionário com esse nome na seção.';
$string['quizfeedbackbandsinvalid'] = 'As faixas de feedback exigem nota positiva e percentuais representáveis, estritamente decrescentes, inferiores a 100 e terminados em zero.';
$string['quizfeedbackconflict'] = 'Utilize uma única mensagem de feedback global ou faixas de feedback por nota, não ambos.';
$string['quizgradecompletion'] = 'A conclusão por nota precisa ser removida antes de definir a nota máxima como zero.';
$string['quizgradefeedback'] = 'Substitua ou remova explicitamente o feedback global existente ao alterar a nota máxima.';
$string['quizgradehistory'] = 'Registros ou regras de avaliação existentes impedem esta alteração da nota máxima.';
$string['quizgradeinvalid'] = 'A nota máxima deve ser não negativa e representável na precisão de notas do Moodle.';
$string['quizgradeitemlocked'] = 'O item do questionário no boletim está bloqueado. Nenhuma configuração foi alterada.';
$string['quizgradeupdatefailed'] = 'A atualização nativa da nota não produziu o resultado esperado.';
$string['quizplanchanged'] = 'O plano de criação do questionário mudou. Gere uma nova prévia.';
$string['quizreviewattemptrequired'] = 'A revisão da tentativa durante a tentativa não pode ser desativada.';
$string['quizreviewdeferredduring'] = 'O feedback adiado não está disponível durante a tentativa.';
$string['quizreviewmarksrequiremax'] = 'Exibir notas exige exibir as notas máximas nesta versão do Moodle.';
$string['quizreviewoptionunsupported'] = 'Opção de revisão não suportada: {$a}';
$string['quizreviewoverallfeedbackduring'] = 'O feedback global não pode ser exibido durante uma tentativa.';
$string['quizreviewrequiresattempt'] = 'Esta opção exige a revisão da tentativa no mesmo período.';
$string['quizreviewunsupported'] = 'Os períodos de revisão não estão disponíveis nesta versão do Moodle.';
$string['quizunexpectedgradeitem'] = 'Foi criado um item inesperado no boletim para um questionário com nota zero.';
$string['quizversionnotpersisted'] = 'A versão solicitada da questão não foi persistida.';
$string['quizversionunsupported'] = 'A fixação de versões das questões não é suportada nesta versão do Moodle.';
$string['validation_profile_certification'] = 'Certificação';
$string['validation_profile_certification_description'] = 'Referência para fluxos de certificação. Limites de tempo, tentativas, divulgação de respostas e proctoring permanecem recomendações, salvo exigência explícita da política local.';
$string['validation_profile_custom'] = 'Personalizado';
$string['validation_profile_custom_description'] = 'Regras definidas pelo solicitante. A instituição ou responsável pela avaliação determina os requisitos obrigatórios e as recomendações.';
$string['validation_profile_formative'] = 'Formativo';
$string['validation_profile_formative_description'] = 'Referência para prática e feedback formativo. As recomendações são consultivas e podem ser substituídas ou ampliadas.';
$string['validation_profile_summative'] = 'Somativo';
$string['validation_profile_summative_description'] = 'Referência para avaliação com nota. As recomendações são consultivas e devem respeitar o desenho avaliativo local.';
$string['validation_result_fail'] = 'Esta condição obrigatória não foi atendida.';
$string['validation_result_not_checked'] = 'Os dados necessários não estão disponíveis ou não podem ser interpretados nesta versão do Moodle.';
$string['validation_result_pass'] = 'O valor observado atende a esta regra.';
$string['validation_result_warning'] = 'Esta recomendação não foi atendida; avalie-a conforme o desenho da avaliação.';
$string['validation_rule_answers_hidden_while_open_reason'] = 'Controlar a divulgação das respostas enquanto o questionário permanece aberto pode reduzir compartilhamentos não intencionais.';
$string['validation_rule_answers_hidden_while_open_recommendation'] = 'Verifique se a indicação de acerto e a resposta correta devem permanecer ocultas enquanto o questionário estiver aberto.';
$string['validation_rule_feedback_after_close_reason'] = 'O feedback após o encerramento pode apoiar a revisão e a consolidação da aprendizagem.';
$string['validation_rule_feedback_after_close_recommendation'] = 'Avalie se deve disponibilizar feedback específico, geral ou global após o encerramento.';
$string['validation_rule_finite_attempts_reason'] = 'Um número limitado de tentativas pode ser apropriado em avaliações controladas.';
$string['validation_rule_finite_attempts_recommendation'] = 'Confirme a política de tentativas; no Moodle, zero representa tentativas ilimitadas.';
$string['validation_rule_positive_grade_reason'] = 'Uma nota positiva pode ser relevante quando o questionário compõe uma avaliação.';
$string['validation_rule_positive_grade_recommendation'] = 'Confirme se o questionário deve contribuir com uma nota positiva para o livro de notas do curso.';
$string['validation_rule_practice_attempts_reason'] = 'A prática repetida pode se beneficiar de mais de uma tentativa.';
$string['validation_rule_practice_attempts_recommendation'] = 'Se o objetivo for praticar, considere permitir mais de uma tentativa.';
$string['validation_rule_question_feedback_available_reason'] = 'O feedback específico ou geral das questões deve ser configurado em um período de revisão alcançável.';
$string['validation_rule_question_feedback_available_recommendation'] = 'Habilite a revisão da tentativa e o feedback específico ou geral imediatamente após o envio ou em um período posterior alcançável.';
$string['validation_rule_questions_present_reason'] = 'Um questionário sem questões ainda não está pronto para disponibilização.';
$string['validation_rule_questions_present_recommendation'] = 'Adicione ou selecione ao menos uma questão antes de disponibilizar o questionário.';
$string['validation_rule_time_limit_reason'] = 'Um limite de tempo pode ser relevante em alguns fluxos de certificação.';
$string['validation_rule_time_limit_recommendation'] = 'Confirme se a instituição ou o desenho da avaliação exige um limite de tempo.';

$string['bulkappendonly'] = 'O lote somente pode acrescentar questões ao final, sem deslocar slots existentes.';
