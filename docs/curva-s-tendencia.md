# Tendência da Curva S

A linha laranja representa a diferença atual entre o Realizado acumulado e o Programado. No último ponto realizado, calcula-se `D = Realizado - Programado`. Para cada período seguinte, usa-se o Programado já calculado pelo sistema:

`Tendência(t) = min(100, max(0, Programado(t) + D))`

A linha começa exatamente no último Realizado; os períodos anteriores ficam sem tendência. Uma vantagem acompanha a curva programada acima dela, e um atraso continua abaixo dela, sem estimar recuperação. Se não houver Programado no ponto de referência, a tendência não é exibida. Os valores de Realizado, Programado e os lançamentos não são alterados.

A projeção é recalculada com o Realizado disponível na data consultada. Correções posteriores não afetam uma consulta histórica cujo corte as precede. As datas dos períodos e a curva Programada existente determinam o traçado; a frequência e os horários dos lançamentos não estimam velocidade.

## Exemplo

Se o Realizado da Elétrica for 13% e o Programado na mesma data for 5%, `D = 8` pontos percentuais. Quando a curva Programada avançar para 20%, 35% e 100%, a tendência será 28%, 43% e 100%, respectivamente. O limite é aplicado entre 0% e 100%.
