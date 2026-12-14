// Dana already has the team's write grant, and the app has registered the freeze policy.
export const phpTerminal = {
  label: 'PHP',
  title: 'PHP (Tinker)',
  terminal: [
    { prompt: '>' },
    { command: 'use KirchDev\\Pbac\\Facades\\Pbac;' },
    {
      command:
        "Pbac::inContext($team, fn () => $dana->can('repositories.write', $api))"
    },
    { output: '= \u001B[32mtrue\u001B[39m\n' },
    {
      command:
        "Pbac::policies()->save('freeze', 'all', permissions: ['repositories.write'], context: $team)"
    },
    { output: '= 1\n' },
    {
      command:
        "Pbac::inContext($team, fn () => $dana->can('repositories.write', $api))"
    },
    { output: '= \u001B[31mfalse\u001B[39m\n' },
    { command: 'Pbac::lastDecision()->reason()' },
    { output: '= "pbac.policy_denied"\n' },
    { command: 'Pbac::lastDecision()->trace()->formatted()' },
    {
      output:
        '= "policy_denied(id=1, name=freeze, context_type=team, context_id=1)"'
    }
  ]
};
