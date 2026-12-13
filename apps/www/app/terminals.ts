// This session assumes the team, user, repository, and freeze policy already exist.
export const phpTerminal = {
  label: 'PHP',
  title: 'PHP (Tinker)',
  terminal: [
    { prompt: '>' },
    { command: 'use KirchDev\\Pbac\\Facades\\Pbac;' },
    { command: "$ability = 'repositories.write';" },
    { command: '$write = fn () => $dana->can($ability, $api);' },
    { command: '$check = fn () => Pbac::inContext($team, $write);' },
    { command: '$check()' },
    { output: '= \u001B[31mfalse\u001B[39m\n' },
    { command: "$roles = config('pbac.models.role');" },
    { command: "$member = $roles::findOrCreate('member', $team);" },
    { command: '$member->givePermissionTo($ability);' },
    { command: '$dana->assignRole($member, context: $team);' },
    { command: '$check()' },
    { output: '= \u001B[32mtrue\u001B[39m\n' },
    {
      command:
        "Pbac::policies()->save('freeze', 'all', permissions: [$ability], context: $team);"
    },
    { command: '$check()' },
    { output: '= \u001B[31mfalse\u001B[39m\n' },
    { command: 'Pbac::lastDecision()->trace()->formatted()' },
    {
      output:
        '= "policy_denied(id=1, name=freeze, context_type=team, context_id=1)"'
    }
  ]
};
