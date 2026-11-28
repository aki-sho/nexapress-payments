<table><thead><tr><th>日時</th><th>明細</th><th>増減</th></tr></thead><tbody>
<?php foreach ($moves as $move): ?>
    <tr><td><?= $date($move['created_at']) ?></td><td><?= e($move['description']) ?></td>
        <td><?= (int)$move['delta'] > 0 ? '+' : '' ?><?= number_format((int)$move['delta']) ?> pt</td></tr>
<?php endforeach; ?>
</tbody></table>
